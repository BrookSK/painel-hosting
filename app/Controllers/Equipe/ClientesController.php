<?php

declare(strict_types=1);

namespace LRV\App\Controllers\Equipe;

use LRV\App\Services\Audit\AuditLogService;
use LRV\Core\BancoDeDados;
use LRV\Core\Http\Requisicao;
use LRV\Core\Http\Resposta;
use LRV\Core\Jobs\RepositorioJobs;
use LRV\Core\View;

final class ClientesController
{
    public function listar(Requisicao $req): Resposta
    {
        $pdo    = BancoDeDados::pdo();
        $busca  = trim((string)($req->query['q'] ?? ''));
        $showHidden = (string)($req->query['hidden'] ?? '') === '1';
        $hiddenFilter = $showHidden ? '' : ' AND (c.hidden_at IS NULL)';

        $sortMap = [
            'nome'       => 'c.name ASC',
            'cadastro'   => 'c.created_at DESC',
            'atividade'  => 'c.last_login_at DESC',
            'vps'        => 'total_vps DESC',
            'assinaturas'=> 'assinaturas_ativas DESC, total_assinaturas DESC',
            'recursos'   => 'total_cpu DESC, total_ram DESC',
        ];
        $sort = trim((string)($req->query['sort'] ?? ''));
        $orderBy = $sortMap[$sort] ?? 'c.id DESC';

        $baseSelect = "SELECT c.id, c.name, c.email, c.mobile_phone, c.created_at, c.hidden_at, c.last_login_at,
                        COUNT(DISTINCT v.id) AS total_vps,
                        COALESCE(SUM(DISTINCT v.cpu), 0) AS total_cpu,
                        COALESCE(SUM(DISTINCT v.ram), 0) AS total_ram,
                        COUNT(DISTINCT sub.id) AS total_assinaturas,
                        SUM(CASE WHEN sub.status IN ('active','ACTIVE') THEN 1 ELSE 0 END) AS assinaturas_ativas
                 FROM clients c
                 LEFT JOIN vps v ON v.client_id = c.id AND v.deleted_at IS NULL
                 LEFT JOIN subscriptions sub ON sub.client_id = c.id";

        if ($busca !== '') {
            $s = $pdo->prepare(
                "{$baseSelect}
                 WHERE (c.name LIKE :q OR c.email LIKE :q){$hiddenFilter}
                 GROUP BY c.id ORDER BY {$orderBy} LIMIT 200"
            );
            $s->execute([':q' => '%' . $busca . '%']);
        } else {
            $s = $pdo->query(
                "{$baseSelect}
                 WHERE 1=1{$hiddenFilter}
                 GROUP BY c.id ORDER BY {$orderBy} LIMIT 500"
            );
        }

        $clientes = $s->fetchAll();

        return Resposta::html(View::renderizar(__DIR__ . '/../../Views/equipe/clientes-listar.php', [
            'clientes'    => is_array($clientes) ? $clientes : [],
            'busca'       => $busca,
            'showHidden'  => $showHidden,
            'sort'        => $sort,
        ]));
    }

    public function novo(Requisicao $req): Resposta
    {
        return Resposta::html(View::renderizar(__DIR__ . '/../../Views/equipe/cliente-editar.php', [
            'cliente' => ['id' => null, 'name' => '', 'email' => '', 'phone' => '', 'cpf_cnpj' => ''],
            'planos'  => $this->planos(),
            'ok'      => '',
            'erro'    => '',
        ]));
    }

    public function editar(Requisicao $req): Resposta
    {
        $id = (int)($req->query['id'] ?? 0);
        if ($id <= 0) return Resposta::redirecionar('/equipe/clientes');

        $pdo = BancoDeDados::pdo();
        $s   = $pdo->prepare('SELECT id, name, email, phone, cpf_cnpj FROM clients WHERE id = :id');
        $s->execute([':id' => $id]);
        $cliente = $s->fetch();
        if (!is_array($cliente)) return Resposta::texto('Cliente não encontrado.', 404);

        return Resposta::html(View::renderizar(__DIR__ . '/../../Views/equipe/cliente-editar.php', [
            'cliente' => $cliente,
            'planos'  => $this->planos(),
            'ok'      => '',
            'erro'    => '',
        ]));
    }

    public function ver(Requisicao $req): Resposta
    {
        $id = (int)($req->query['id'] ?? 0);
        if ($id <= 0) return Resposta::redirecionar('/equipe/clientes');

        $pdo = BancoDeDados::pdo();
        $s   = $pdo->prepare('SELECT * FROM clients WHERE id = :id');
        $s->execute([':id' => $id]);
        $cliente = $s->fetch();
        if (!is_array($cliente)) return Resposta::texto('Cliente não encontrado.', 404);

        $vps = $pdo->prepare(
            "SELECT v.id, v.container_id, v.status, v.cpu, v.ram, v.storage, p.name AS plan_name
             FROM vps v LEFT JOIN plans p ON p.id = v.plan_id
             WHERE v.client_id = :id AND v.deleted_at IS NULL ORDER BY v.id DESC"
        );
        $vps->execute([':id' => $id]);

        $subs = $pdo->prepare(
            "SELECT s.id, s.status, s.next_due_date, s.created_at, p.name AS plan_name, p.price_monthly, p.price_monthly_usd, p.currency
             FROM subscriptions s LEFT JOIN plans p ON p.id = s.plan_id
             WHERE s.client_id = :id ORDER BY s.id DESC"
        );
        $subs->execute([':id' => $id]);

        return Resposta::html(View::renderizar(__DIR__ . '/../../Views/equipe/cliente-ver.php', [
            'cliente'      => $cliente,
            'vps'          => $vps->fetchAll() ?: [],
            'assinaturas'  => $subs->fetchAll() ?: [],
            'planos'       => $this->planos($id),
            'linkPagamento' => (function (): string {
                $l = (string) ($_SESSION['payment_link_gerado'] ?? '');
                unset($_SESSION['payment_link_gerado']);
                return $l;
            })(),
            'ok'           => (function (): string {
                $m = (string) ($_SESSION['flash_success'] ?? '');
                unset($_SESSION['flash_success']);
                return $m;
            })(),
            'erro'         => (function (): string {
                $m = (string) ($_SESSION['flash_error'] ?? '');
                unset($_SESSION['flash_error']);
                return $m;
            })(),
        ]));
    }

    /** Raízes extras (por cliente) que o cliente pode incluir no backup. */
    public function backupRaizes(Requisicao $req): Resposta
    {
        $id = (int)($req->post['id'] ?? 0);
        if ($id <= 0) return Resposta::redirecionar('/equipe/clientes');

        $linhas = preg_split('/\r\n|\r|\n/', (string)($req->post['raizes'] ?? '')) ?: [];
        $raizes = [];
        foreach ($linhas as $l) {
            $l = trim($l);
            if ($l === '') continue;
            try {
                // valida com o id real e guarda com o placeholder original
                \LRV\App\Services\Seguranca\ValidadorInfra::formatoCaminhoBackup(str_replace('{cliente_id}', (string)$id, $l));
            } catch (\InvalidArgumentException $e) {
                $_SESSION['flash_error'] = 'Pasta inválida "' . mb_substr($l, 0, 120) . '": ' . $e->getMessage();
                return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
            }
            $raizes[] = rtrim(str_replace('\\', '/', $l), '/');
        }
        $raizes = array_values(array_unique($raizes));
        if (count($raizes) > 10) {
            $_SESSION['flash_error'] = 'Máximo de 10 pastas.';
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
        }

        try {
            BancoDeDados::pdo()->prepare('UPDATE clients SET backup_extra_roots = :r WHERE id = :id')->execute([
                ':r' => $raizes === [] ? null : json_encode($raizes, JSON_UNESCAPED_SLASHES),
                ':id' => $id,
            ]);
        } catch (\Throwable) {
            $_SESSION['flash_error'] = 'Rode a migration 2026_10_14_0101 antes de usar este recurso.';
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
        }

        $_SESSION['flash_success'] = 'Pastas liberadas para backup atualizadas.';
        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id . '&ok=backup_raizes');
    }

    public function salvar(Requisicao $req): Resposta
    {
        $id     = (int)($req->post['id'] ?? 0);

        // Toggle tester flag (from cliente-ver page)
        if (!empty($req->post['toggle_tester']) && $id > 0) {
            $pdo = BancoDeDados::pdo();
            $pdo->prepare('UPDATE clients SET is_tester = IF(is_tester = 1, 0, 1) WHERE id = :id')->execute([':id' => $id]);
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
        }

        // Segurança: liberar/bloquear provisionamento pela API e acesso direto ao servidor
        foreach (['toggle_api_provisioning' => 'api_provisioning_enabled', 'toggle_host_access' => 'host_access_enabled'] as $campoPost => $coluna) {
            if (!empty($req->post[$campoPost]) && $id > 0) {
                $pdo = BancoDeDados::pdo();
                $pdo->prepare("UPDATE clients SET {$coluna} = IF({$coluna} = 1, 0, 1) WHERE id = :id")->execute([':id' => $id]);
                $novo = $pdo->prepare("SELECT {$coluna} FROM clients WHERE id = :id");
                $novo->execute([':id' => $id]);
                (new AuditLogService())->registrar('team', \LRV\Core\Auth::equipeId(), 'client.' . $coluna, 'client', $id,
                    ['valor' => (int) $novo->fetchColumn()], $req);
                return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
            }
        }

        // Toggle managed flag (cliente gerenciado)
        if (!empty($req->post['toggle_managed']) && $id > 0) {
            $pdo = BancoDeDados::pdo();
            $pdo->prepare('UPDATE clients SET is_managed = IF(is_managed = 1, 0, 1), managed_show_all_tabs = IF(is_managed = 1, 0, managed_show_all_tabs) WHERE id = :id')->execute([':id' => $id]);
            // Limpar cache de sessão se existir
            unset($_SESSION['_cache_is_managed'], $_SESSION['_cache_managed_show_all_tabs'], $_SESSION['_cache_is_managed_id']);
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
        }

        // Toggle managed_show_all_tabs flag
        if (!empty($req->post['toggle_managed_show_all_tabs']) && $id > 0) {
            $pdo = BancoDeDados::pdo();
            $pdo->prepare('UPDATE clients SET managed_show_all_tabs = IF(managed_show_all_tabs = 1, 0, 1) WHERE id = :id')->execute([':id' => $id]);
            // Limpar cache de sessão se existir
            unset($_SESSION['_cache_is_managed'], $_SESSION['_cache_managed_show_all_tabs'], $_SESSION['_cache_is_managed_id']);
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
        }

        $nome   = trim((string)($req->post['name'] ?? ''));
        $email  = trim(strtolower((string)($req->post['email'] ?? '')));
        $phone  = trim((string)($req->post['phone'] ?? ''));
        $cpf    = trim((string)($req->post['cpf_cnpj'] ?? ''));
        $senha  = (string)($req->post['password'] ?? '');

        if ($nome === '' || $email === '') {
            return $this->renderErro($id, $nome, $email, $phone, $cpf, 'Nome e e-mail são obrigatórios.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->renderErro($id, $nome, $email, $phone, $cpf, 'E-mail inválido.');
        }

        // CPF/CNPJ (aceita os dois). Opcional, mas se preenchido precisa ser válido.
        // Normaliza para só dígitos para manter o banco consistente e o Asaas feliz.
        if ($cpf !== '') {
            if (!\LRV\Core\Documento::valido($cpf)) {
                return $this->renderErro($id, $nome, $email, $phone, $cpf, 'CPF ou CNPJ inválido. Confira o número ou deixe o campo em branco.');
            }
            $cpf = \LRV\Core\Documento::normalizar($cpf);
        }
        if ($id <= 0 && $senha === '') {
            return $this->renderErro($id, $nome, $email, $phone, $cpf, 'Informe uma senha para o novo cliente.');
        }

        $pdo = BancoDeDados::pdo();

        // Verificar e-mail duplicado
        $dup = $pdo->prepare('SELECT id FROM clients WHERE email = :e AND id != :id');
        $dup->execute([':e' => $email, ':id' => $id ?: 0]);
        if ($dup->fetchColumn()) {
            return $this->renderErro($id, $nome, $email, $phone, $cpf, 'Este e-mail já está cadastrado.');
        }

        try {
            if ($id > 0) {
                if ($senha !== '') {
                    $pdo->prepare('UPDATE clients SET name=:n, email=:e, phone=:p, cpf_cnpj=:c, password=:pw WHERE id=:id')
                        ->execute([':n' => $nome, ':e' => $email, ':p' => $phone, ':c' => $cpf, ':pw' => password_hash($senha, PASSWORD_BCRYPT), ':id' => $id]);
                } else {
                    $pdo->prepare('UPDATE clients SET name=:n, email=:e, phone=:p, cpf_cnpj=:c WHERE id=:id')
                        ->execute([':n' => $nome, ':e' => $email, ':p' => $phone, ':c' => $cpf, ':id' => $id]);
                }
            } else {
                $pdo->prepare('INSERT INTO clients (name, email, phone, cpf_cnpj, password, created_at) VALUES (:n,:e,:p,:c,:pw,:dt)')
                    ->execute([':n' => $nome, ':e' => $email, ':p' => $phone, ':c' => $cpf, ':pw' => password_hash($senha, PASSWORD_BCRYPT), ':dt' => date('Y-m-d H:i:s')]);
                $id = (int)$pdo->lastInsertId();
            }
        } catch (\Throwable) {
            return $this->renderErro($id, $nome, $email, $phone, $cpf, 'Erro ao salvar. Verifique os dados.');
        }

        (new AuditLogService())->registrar('team', \LRV\Core\Auth::equipeId(),
            $id > 0 ? 'client.update' : 'client.create', 'client', $id,
            ['email' => $email], $req);

        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
    }

    /**
     * "Isentar de cobrança" (parceria/cortesia): cancela as recorrências no Asaas/Stripe,
     * mantém as assinaturas ativas sem vencimento e religa VPS suspensas por pagamento.
     * Sem o ID do gateway, webhooks antigos não acham mais a assinatura e não suspendem.
     */
    public function isentarCobranca(Requisicao $req): Resposta
    {
        $clienteId = (int)($req->post['client_id'] ?? 0);
        if ($clienteId <= 0) return Resposta::texto('Dados inválidos.', 400);

        $pdo = BancoDeDados::pdo();
        $c = $pdo->prepare('SELECT id FROM clients WHERE id = :id');
        $c->execute([':id' => $clienteId]);
        if (!$c->fetch()) return Resposta::texto('Cliente não encontrado.', 404);

        $s = $pdo->prepare("SELECT id, vps_id, asaas_subscription_id, stripe_subscription_id FROM subscriptions
                            WHERE client_id = :c AND UPPER(status) <> 'CANCELED'");
        $s->execute([':c' => $clienteId]);
        $subs = $s->fetchAll() ?: [];
        if ($subs === []) {
            $_SESSION['flash_error'] = 'Este cliente não tem assinaturas ativas para isentar.';
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $clienteId);
        }

        $asaas = null;
        $falhas = [];
        $isentadas = 0;
        foreach ($subs as $sub) {
            $asaasId = trim((string)($sub['asaas_subscription_id'] ?? ''));
            $stripeId = trim((string)($sub['stripe_subscription_id'] ?? ''));
            try {
                if ($asaasId !== '') {
                    $asaas ??= new \LRV\App\Services\Billing\Asaas\AsaasApi(new \LRV\App\Services\Http\ClienteHttp());
                    try {
                        $asaas->cancelarAssinatura($asaasId);
                    } catch (\LRV\App\Services\Billing\Asaas\AsaasExcecao $e) {
                        if ($e->status !== 404) throw $e;
                    }
                }
                if ($stripeId !== '') {
                    try {
                        (new \LRV\App\Services\Billing\Stripe\StripeCheckoutService())->cancelarAssinatura($stripeId);
                    } catch (\Throwable $e) {
                        $m = strtolower($e->getMessage());
                        if (!str_contains($m, 'no such subscription') && !str_contains($m, 'canceled') && !str_contains($m, 'resource_missing')) throw $e;
                    }
                }
            } catch (\Throwable $e) {
                // Não isenta sem cancelar no gateway: senão o cliente continua recebendo boleto
                $falhas[] = 'Assinatura #' . (int)$sub['id'] . ': ' . $e->getMessage();
                continue;
            }

            $pdo->prepare("UPDATE subscriptions SET status = 'active', next_due_date = NULL,
                             asaas_subscription_id = NULL, stripe_subscription_id = NULL WHERE id = :id")
                ->execute([':id' => (int)$sub['id']]);
            $isentadas++;

            // Encerra suspensões pendentes e religa a VPS se ela foi suspensa por falta de pagamento
            $vpsId = (int)($sub['vps_id'] ?? 0);
            if ($vpsId > 0) {
                $jobs = $pdo->query("SELECT id, payload FROM jobs WHERE status = 'pending' AND type = 'suspender_vps' ORDER BY id DESC LIMIT 500")->fetchAll() ?: [];
                foreach ($jobs as $j) {
                    $p = json_decode((string)($j['payload'] ?? ''), true);
                    if (is_array($p) && (int)($p['vps_id'] ?? 0) === $vpsId) {
                        $pdo->prepare("UPDATE jobs SET status = 'completed', log = CONCAT(COALESCE(log,''), :m), updated_at = :u WHERE id = :id AND status = 'pending'")
                            ->execute([':m' => "\n[CANCELADO] cliente isento de cobrança - " . date('Y-m-d H:i:s'), ':u' => date('Y-m-d H:i:s'), ':id' => (int)$j['id']]);
                    }
                }
                $st = $pdo->prepare("SELECT status FROM vps WHERE id = :id AND deleted_at IS NULL");
                $st->execute([':id' => $vpsId]);
                if ((string)$st->fetchColumn() === 'suspended_payment') {
                    try { (new RepositorioJobs())->criar('reativar_vps', ['vps_id' => $vpsId]); } catch (\Throwable) {}
                }
            }
        }

        (new AuditLogService())->registrar('team', \LRV\Core\Auth::equipeId(),
            'client.billing_exempt', 'client', $clienteId,
            ['assinaturas_isentadas' => $isentadas, 'falhas' => $falhas], $req);

        if ($falhas !== []) {
            $_SESSION['flash_error'] = 'Isentadas: ' . $isentadas . '. Não foi possível cancelar no gateway: ' . implode(' | ', $falhas);
        } else {
            $_SESSION['flash_success'] = 'Cliente isento de cobrança: ' . $isentadas . ' assinatura(s) sem novas cobranças e sem suspensão.';
        }
        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $clienteId);
    }

    public function assinarPlano(Requisicao $req): Resposta
    {
        $clienteId = (int)($req->post['client_id'] ?? 0);
        $planoId   = (int)($req->post['plan_id'] ?? 0);

        if ($clienteId <= 0 || $planoId <= 0) {
            return Resposta::texto('Dados inválidos.', 400);
        }

        $pdo = BancoDeDados::pdo();

        $c = $pdo->prepare('SELECT id FROM clients WHERE id = :id');
        $c->execute([':id' => $clienteId]);
        if (!$c->fetch()) return Resposta::texto('Cliente não encontrado.', 404);

        $p = $pdo->prepare("SELECT id, name, cpu, ram, storage FROM plans WHERE id = :id AND status = 'active'");
        $p->execute([':id' => $planoId]);
        $plano = $p->fetch();
        if (!is_array($plano)) return Resposta::texto('Plano inválido.', 404);

        $agora = date('Y-m-d H:i:s');

        $pdo->beginTransaction();
        try {
            // Criar VPS
            $insVps = $pdo->prepare('INSERT INTO vps (client_id, server_id, container_id, cpu, ram, storage, status, created_at, plan_id) VALUES (:c, NULL, NULL, :cpu, :ram, :st, :s, :cr, :pid)');
            $insVps->execute([
                ':c'   => $clienteId,
                ':cpu' => (int)$plano['cpu'],
                ':ram' => (int)$plano['ram'],
                ':st'  => (int)$plano['storage'],
                ':s'   => 'pending_provisioning',
                ':cr'  => $agora,
                ':pid' => $planoId,
            ]);
            $vpsId = (int)$pdo->lastInsertId();

            // Criar assinatura gratuita (status active, sem gateway)
            $insSub = $pdo->prepare('INSERT INTO subscriptions (client_id, vps_id, plan_id, status, next_due_date, created_at) VALUES (:c, :v, :p, :s, :n, :cr)');
            $insSub->execute([
                ':c'  => $clienteId,
                ':v'  => $vpsId,
                ':p'  => $planoId,
                ':s'  => 'active',
                ':n'  => null,
                ':cr' => $agora,
            ]);
            $subId = (int)$pdo->lastInsertId();

            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            return Resposta::texto('Erro ao dar plano: ' . $e->getMessage(), 500);
        }

        // Enfileirar provisionamento automático
        try {
            (new RepositorioJobs())->criar('provisionar_vps', ['vps_id' => $vpsId]);
        } catch (\Throwable) {}

        (new AuditLogService())->registrar('team', \LRV\Core\Auth::equipeId(),
            'client.grant_plan', 'subscription', $subId,
            ['client_id' => $clienteId, 'plan_id' => $planoId, 'vps_id' => $vpsId, 'free' => true], $req);

        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $clienteId . '&ok=assinatura_criada');
    }

    /**
     * Gera um link público de pagamento para um cliente + plano.
     * O cliente abre o link sem login e paga por lá.
     */
    public function gerarLinkPagamento(Requisicao $req): Resposta
    {
        $clienteId = (int) ($req->post['client_id'] ?? 0);
        $planoId   = (int) ($req->post['plan_id'] ?? 0);
        $currency  = strtoupper(trim((string) ($req->post['currency'] ?? 'BRL'))) === 'USD' ? 'USD' : 'BRL';
        $periodo   = (int) ($req->post['periodo'] ?? 1);

        // Data limite do primeiro pagamento (opcional). Só vale para BRL (Asaas).
        $primeiroVenc = trim((string) ($req->post['first_due_date'] ?? ''));
        if ($primeiroVenc !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $primeiroVenc) !== 1 || $primeiroVenc < date('Y-m-d')) {
                return Resposta::redirecionar('/equipe/clientes/ver?id=' . $clienteId . '&erro=link_data');
            }
        } else {
            $primeiroVenc = null;
        }

        if ($clienteId <= 0 || $planoId <= 0) {
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $clienteId . '&erro=link_dados');
        }

        try {
            $service = new \LRV\App\Services\Billing\PaymentLinkService();
            $resultado = $service->gerar(
                $clienteId,
                $planoId,
                [],
                $periodo,
                $currency,
                \LRV\Core\Auth::equipeId(),
                30,
                $primeiroVenc,
            );
        } catch (\Throwable $e) {
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $clienteId . '&erro=link_falha');
        }

        (new AuditLogService())->registrar('team', \LRV\Core\Auth::equipeId(),
            'client.payment_link', 'payment_link', (int) ($resultado['id'] ?? 0),
            ['client_id' => $clienteId, 'plan_id' => $planoId, 'currency' => $currency, 'periodo' => $periodo], $req);

        // Guardar o link na sessão para exibir uma única vez na tela do cliente
        $_SESSION['payment_link_gerado'] = (string) ($resultado['url'] ?? '');

        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $clienteId . '&ok=link_gerado');
    }

    // ── helpers ─────────────────────────────────────────────
    private function planos(int $clientId = 0): array
    {
        try {
            if ($clientId > 0) {
                // Planos públicos + planos exclusivos deste cliente
                $s = BancoDeDados::pdo()->prepare("SELECT id, name, price_monthly, price_monthly_usd, currency, cpu, ram, storage, client_id FROM plans WHERE status = 'active' AND (client_id IS NULL OR client_id = :cid) ORDER BY client_id DESC, price_monthly ASC");
                $s->execute([':cid' => $clientId]);
                return $s->fetchAll() ?: [];
            }
            $s = BancoDeDados::pdo()->query("SELECT id, name, price_monthly, price_monthly_usd, currency, cpu, ram, storage, client_id FROM plans WHERE status = 'active' ORDER BY price_monthly ASC");
            return $s->fetchAll() ?: [];
        } catch (\Throwable) {
            try {
                $s = BancoDeDados::pdo()->query("SELECT id, name, price_monthly, price_monthly_usd, currency, cpu, ram, storage FROM plans WHERE status = 'active' ORDER BY price_monthly ASC");
                return $s->fetchAll() ?: [];
            } catch (\Throwable) { return []; }
        }
    }

    private function renderErro(int $id, string $nome, string $email, string $phone, string $cpf, string $erro): Resposta
    {
        return Resposta::html(View::renderizar(__DIR__ . '/../../Views/equipe/cliente-editar.php', [
            'cliente' => ['id' => $id ?: null, 'name' => $nome, 'email' => $email, 'phone' => $phone, 'cpf_cnpj' => $cpf],
            'planos'  => $this->planos(),
            'ok'      => '',
            'erro'    => $erro,
        ]), 422);
    }

    public function ocultar(Requisicao $req): Resposta
    {
        $id = (int)($req->post['id'] ?? 0);
        if ($id <= 0) {
            return Resposta::texto('ID inválido.', 400);
        }

        $pdo = BancoDeDados::pdo();
        $stmt = $pdo->prepare('SELECT id, hidden_at FROM clients WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $c = $stmt->fetch();
        if (!is_array($c)) {
            return Resposta::texto('Cliente não encontrado.', 404);
        }

        $isHidden = ($c['hidden_at'] ?? null) !== null;
        if ($isHidden) {
            $pdo->prepare('UPDATE clients SET hidden_at = NULL WHERE id = :id')->execute([':id' => $id]);
        } else {
            $pdo->prepare('UPDATE clients SET hidden_at = :h WHERE id = :id')->execute([':h' => date('Y-m-d H:i:s'), ':id' => $id]);
        }

        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
    }

    public function deletar(Requisicao $req): Resposta
    {
        $id = (int)($req->post['id'] ?? 0);
        if ($id <= 0) {
            return Resposta::texto('ID inválido.', 400);
        }

        $pdo = BancoDeDados::pdo();
        $stmt = $pdo->prepare('SELECT id FROM clients WHERE id = :id');
        $stmt->execute([':id' => $id]);
        if (!$stmt->fetch()) {
            return Resposta::texto('Cliente não encontrado.', 404);
        }

        // Exclusão completa em segundo plano: cancela cobranças, remove containers e
        // dados no servidor e apaga tudo do banco. O cliente é bloqueado na hora.
        try {
            $jobId = (new \LRV\App\Services\Clientes\ClienteExclusaoService())
                ->agendarExclusao($id, \LRV\Core\Auth::equipeId());
        } catch (\Throwable $e) {
            $_SESSION['flash_error'] = $e->getMessage();
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
        }

        $_SESSION['flash_success'] = 'Exclusão agendada (job #' . $jobId . '). O cliente já está bloqueado; acompanhe o andamento nesta página.';
        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
    }

    public function inativar(Requisicao $req): Resposta
    {
        $id = (int)($req->post['id'] ?? 0);
        if ($id <= 0) {
            return Resposta::texto('ID inválido.', 400);
        }
        $motivo = trim((string)($req->post['motivo'] ?? ''));
        try {
            $n = (new \LRV\App\Services\Clientes\ClienteExclusaoService())->inativar($id, \LRV\Core\Auth::equipeId(), $motivo);
            $_SESSION['flash_success'] = 'Cliente inativado. ' . $n . ' VPS enviada(s) para suspensão.';
        } catch (\Throwable $e) {
            $_SESSION['flash_error'] = 'Erro ao inativar: ' . $e->getMessage();
        }
        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
    }

    public function reativar(Requisicao $req): Resposta
    {
        $id = (int)($req->post['id'] ?? 0);
        if ($id <= 0) {
            return Resposta::texto('ID inválido.', 400);
        }
        $pdo = BancoDeDados::pdo();
        $s = $pdo->prepare('SELECT deletion_status, deletion_requested_at FROM clients WHERE id = :id');
        $s->execute([':id' => $id]);
        $row = $s->fetch();
        if (!is_array($row)) {
            return Resposta::texto('Cliente não encontrado.', 404);
        }
        $emAndamento = in_array((string) ($row['deletion_status'] ?? ''), ['pending', 'running'], true)
            && strtotime((string) ($row['deletion_requested_at'] ?? 'now')) >= time() - 7200;
        if ($emAndamento) {
            $_SESSION['flash_error'] = 'Este cliente está sendo excluído e não pode ser reativado.';
            return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
        }
        try {
            // Reativar também cancela uma exclusão que falhou
            $pdo->prepare('UPDATE clients SET deletion_status = NULL, deletion_error = NULL WHERE id = :id')->execute([':id' => $id]);
            $n = (new \LRV\App\Services\Clientes\ClienteExclusaoService())->reativar($id, \LRV\Core\Auth::equipeId());
            $_SESSION['flash_success'] = 'Cliente reativado. ' . $n . ' VPS enviada(s) para religar.';
        } catch (\Throwable $e) {
            $_SESSION['flash_error'] = 'Erro ao reativar: ' . $e->getMessage();
        }
        return Resposta::redirecionar('/equipe/clientes/ver?id=' . $id);
    }

    /** Equipe loga como cliente (impersonação). */
    public function impersonar(Requisicao $req): Resposta
    {
        $id = (int)($req->post['id'] ?? 0);
        if ($id <= 0) {
            return Resposta::texto('ID inválido.', 400);
        }

        $pdo = BancoDeDados::pdo();
        $s = $pdo->prepare('SELECT id FROM clients WHERE id = :id');
        $s->execute([':id' => $id]);
        if (!$s->fetch()) {
            return Resposta::texto('Cliente não encontrado.', 404);
        }

        (new AuditLogService())->registrar('team', \LRV\Core\Auth::equipeId(),
            'client.impersonate', 'client', $id, [], $req);

        \LRV\Core\Auth::impersonarCliente($id);

        return Resposta::redirecionar('/cliente/painel');
    }

}
