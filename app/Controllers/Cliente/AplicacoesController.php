<?php

declare(strict_types=1);

namespace LRV\App\Controllers\Cliente;

use LRV\Core\Auth;
use LRV\Core\BancoDeDados;
use LRV\Core\Http\Requisicao;
use LRV\Core\Http\Resposta;
use LRV\Core\View;

final class AplicacoesController
{
    public function listar(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) {
            return Resposta::redirecionar('/cliente/entrar');
        }

        $pdo = BancoDeDados::pdo();
        $cStmt = $pdo->prepare('SELECT name, email FROM clients WHERE id = :id LIMIT 1');
        $cStmt->execute([':id' => $clienteId]);
        $cliente = $cStmt->fetch() ?: ['name' => 'Cliente', 'email' => ''];

        $stmt = $pdo->prepare(
            'SELECT a.id, a.vps_id, a.type, a.domain, a.port, a.status, a.repository,
                    a.template_id, a.container_id, a.created_at,
                    t.name AS template_name, t.icon AS template_icon,
                    cd.id AS db_id
             FROM applications a
             INNER JOIN vps v ON v.id = a.vps_id
             LEFT JOIN app_templates t ON t.id = a.template_id
             LEFT JOIN client_databases cd ON cd.application_id = a.id
             WHERE v.client_id = :c
             ORDER BY a.id DESC'
        );
        $stmt->execute([':c' => $clienteId]);
        $aplicacoes = $stmt->fetchAll() ?: [];

        return Resposta::html(View::renderizar(
            __DIR__ . '/../../Views/cliente/aplicacoes-listar.php',
            ['aplicacoes' => $aplicacoes, 'cliente' => $cliente]
        ));
    }

    public function catalogo(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) {
            return Resposta::redirecionar('/cliente/entrar');
        }

        $pdo = BancoDeDados::pdo();

        $templates = $pdo->query('SELECT * FROM app_templates ORDER BY category, name')->fetchAll() ?: [];

        $vpsStmt = $pdo->prepare("SELECT id, cpu, ram, storage, status FROM vps WHERE client_id = :c AND status IN ('active','running') ORDER BY id");
        $vpsStmt->execute([':c' => $clienteId]);
        $vpsList = $vpsStmt->fetchAll() ?: [];

        $cStmt = $pdo->prepare('SELECT name, email FROM clients WHERE id = :id LIMIT 1');
        $cStmt->execute([':id' => $clienteId]);
        $cliente = $cStmt->fetch() ?: ['name' => 'Cliente', 'email' => ''];

        return Resposta::html(View::renderizar(
            __DIR__ . '/../../Views/cliente/aplicacoes-catalogo.php',
            [
                'templates' => $templates,
                'vpsList' => $vpsList,
                'cliente' => $cliente,
                'subdomains_disponiveis' => (new \LRV\App\Services\Infra\SubdomainVerificationService())->listarAtivosDisponiveis($clienteId),
            ]
        ));
    }

    public function instalar(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) {
            return Resposta::json(['ok' => false, 'erro' => 'Não autenticado.'], 401);
        }

        $templateId = (int) ($req->post['template_id'] ?? 0);
        $vpsId = (int) ($req->post['vps_id'] ?? 0);
        $domain = trim((string) ($req->post['domain'] ?? ''));
        $repository = trim((string) ($req->post['repository'] ?? ''));
        $envJson = trim((string) ($req->post['env_json'] ?? ''));

        if ($templateId <= 0 || $vpsId <= 0) {
            return Resposta::json(['ok' => false, 'erro' => 'Dados inválidos.'], 422);
        }

        // Verificar limite de sites/aplicações do plano
        [$podeCriar, $atual, $limite] = \LRV\App\Services\Plans\PlanFeatureService::podeCriarSite($clienteId);
        if (!$podeCriar) {
            return Resposta::json(['ok' => false, 'erro' => "Limite de aplicações atingido ({$atual}/{$limite}). Faça upgrade do seu plano para instalar mais."], 403);
        }

        $pdo = BancoDeDados::pdo();

        // Validar template
        $tStmt = $pdo->prepare('SELECT * FROM app_templates WHERE id = :id LIMIT 1');
        $tStmt->execute([':id' => $templateId]);
        $tpl = $tStmt->fetch();
        if (!is_array($tpl)) {
            return Resposta::json(['ok' => false, 'erro' => 'Template não encontrado.'], 404);
        }

        // Validar VPS pertence ao cliente
        $vStmt = $pdo->prepare("SELECT id FROM vps WHERE id = :v AND client_id = :c AND status IN ('active','running') LIMIT 1");
        $vStmt->execute([':v' => $vpsId, ':c' => $clienteId]);
        if (!$vStmt->fetch()) {
            return Resposta::json(['ok' => false, 'erro' => 'VPS não encontrada ou inativa.'], 403);
        }

        // Validações
        if ((int) ($tpl['requires_domain'] ?? 0) === 1 && $domain === '') {
            // Verificar se pediu domínio temporário
            $gerarTempDomain = (int)($req->post['gerar_temp_domain'] ?? 0) === 1;
            if ($gerarTempDomain) {
                $tempBase = trim((string)\LRV\Core\Settings::obter('infra.temp_domain_base', ''));
                if ($tempBase !== '') {
                    $slug = strtolower(preg_replace('/[^a-z0-9]/', '', (string)($tpl['slug'] ?? 'app')));
                    $domain = $slug . substr(bin2hex(random_bytes(3)), 0, 4) . '.' . $tempBase;
                }
            }
            if ($domain === '') {
                return Resposta::json(['ok' => false, 'erro' => 'Domínio obrigatório para esta aplicação.'], 422);
            }
        }
        if ((int) ($tpl['requires_repo'] ?? 0) === 1 && $repository === '') {
            return Resposta::json(['ok' => false, 'erro' => 'Repositório obrigatório para esta aplicação.'], 422);
        }

        // Validar domínio
        if ($domain !== '' && !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $domain)) {
            return Resposta::json(['ok' => false, 'erro' => 'Domínio inválido.'], 422);
        }

        // Validar repositório
        if ($repository !== '' && !preg_match('#^https?://[a-zA-Z0-9._/-]+\.git$#i', $repository) && !preg_match('#^git@[a-zA-Z0-9._-]+:[a-zA-Z0-9._/-]+\.git$#', $repository)) {
            return Resposta::json(['ok' => false, 'erro' => 'URL do repositório inválida.'], 422);
        }

        // Validar env JSON
        if ($envJson !== '') {
            $envParsed = json_decode($envJson, true);
            if (!is_array($envParsed)) {
                return Resposta::json(['ok' => false, 'erro' => 'Variáveis de ambiente inválidas.'], 422);
            }
        }

        // Auto-assign porta
        $port = (int) ($tpl['default_port'] ?? 80);
        $portCheck = $pdo->prepare('SELECT id FROM ports WHERE port = :p AND status = :s LIMIT 1');
        $portCheck->execute([':p' => $port, ':s' => 'in_use']);
        if ($portCheck->fetch()) {
            // Encontrar porta livre entre 10000-60000
            for ($p = 10000; $p <= 60000; $p++) {
                $portCheck->execute([':p' => $p, ':s' => 'in_use']);
                if (!$portCheck->fetch()) { $port = $p; break; }
            }
        }

        $agora = date('Y-m-d H:i:s');
        $slug = (string) ($tpl['slug'] ?? 'app');

        $pdo->prepare(
            'INSERT INTO applications (vps_id, template_id, type, domain, port, status, repository, environment_json, created_at)
             VALUES (:v, :t, :tp, :d, :p, :s, :r, :e, :c)'
        )->execute([
            ':v' => $vpsId, ':t' => $templateId, ':tp' => $slug,
            ':d' => $domain !== '' ? $domain : null, ':p' => $port,
            ':s' => 'installing', ':r' => $repository !== '' ? $repository : (string) ($tpl['docker_image'] ?? ''),
            ':e' => $envJson !== '' ? $envJson : null, ':c' => $agora,
        ]);

        $appId = (int) $pdo->lastInsertId();

        // Reservar porta
        $pdo->prepare('INSERT INTO ports (port, status, application_id) VALUES (:p, :s, :a) ON DUPLICATE KEY UPDATE status = :s2, application_id = :a2')
            ->execute([':p' => $port, ':s' => 'in_use', ':a' => $appId, ':s2' => 'in_use', ':a2' => $appId]);

        // Criar job
        $repo = new \LRV\Core\Jobs\RepositorioJobs();
        $repo->criar('install_app_template', ['application_id' => $appId]);

        return Resposta::json(['ok' => true, 'application_id' => $appId, 'mensagem' => 'Instalação iniciada.']);
    }

    public function status(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) {
            return Resposta::json(['ok' => false], 401);
        }

        $appId = (int) ($req->query['id'] ?? 0);
        $pdo = BancoDeDados::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.id, a.status, a.logs, a.container_id, a.created_at FROM applications a
             INNER JOIN vps v ON v.id = a.vps_id
             WHERE a.id = :id AND v.client_id = :c LIMIT 1'
        );
        $stmt->execute([':id' => $appId, ':c' => $clienteId]);
        $app = $stmt->fetch();

        if (!is_array($app)) {
            return Resposta::json(['ok' => false, 'erro' => 'Não encontrada.'], 404);
        }

        // Timeout: se está "installing" há mais de 10 minutos, marcar como erro
        if (($app['status'] ?? '') === 'installing') {
            $criadoEm = strtotime((string) ($app['created_at'] ?? ''));
            if ($criadoEm > 0 && (time() - $criadoEm) > 600) {
                // Verificar se o job correspondente está pending/running ou já falhou
                $jobStmt = $pdo->prepare(
                    "SELECT id, status FROM jobs WHERE type = 'install_app_template' AND payload LIKE :p ORDER BY id DESC LIMIT 1"
                );
                $jobStmt->execute([':p' => '%"application_id":' . $appId . '%']);
                $job = $jobStmt->fetch();

                $jobFailed = !is_array($job) || in_array(($job['status'] ?? ''), ['failed', 'completed'], true);
                $jobStuck = is_array($job) && ($job['status'] ?? '') === 'running';

                if ($jobFailed || $jobStuck) {
                    $pdo->prepare("UPDATE applications SET status = 'error', logs = CONCAT(COALESCE(logs,''), '\n[TIMEOUT] Instalação expirou após 10 minutos.') WHERE id = :id")
                        ->execute([':id' => $appId]);
                    $app['status'] = 'error';
                    $app['logs'] = trim(($app['logs'] ?? '') . "\n[TIMEOUT] Instalação expirou após 10 minutos.");
                }
            }
        }

        return Resposta::json(['ok' => true, 'status' => $app['status'], 'logs' => $app['logs'], 'container_id' => $app['container_id']]);
    }

    public function reinstalar(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) return Resposta::redirecionar('/cliente/entrar');

        $appId = (int)($req->post['app_id'] ?? 0);
        if ($appId <= 0) return Resposta::texto('ID inválido.', 400);

        $pdo = BancoDeDados::pdo();
        $stmt = $pdo->prepare("SELECT a.id FROM applications a INNER JOIN vps v ON v.id = a.vps_id WHERE a.id = :id AND v.client_id = :c LIMIT 1");
        $stmt->execute([':id' => $appId, ':c' => $clienteId]);
        if (!$stmt->fetch()) return Resposta::texto('Aplicação não encontrada.', 404);

        $pdo->prepare("UPDATE applications SET status = 'installing', logs = NULL, container_id = NULL WHERE id = :id")
            ->execute([':id' => $appId]);

        (new \LRV\Core\Jobs\RepositorioJobs())->criar('install_app_template', ['application_id' => $appId]);

        return Resposta::redirecionar('/cliente/aplicacoes');
    }

    /** Botão "Regerar SSL" da aplicação (WordPress etc.): reemite o certificado do domínio. */
    public function regerarSsl(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) return Resposta::json(['ok' => false, 'erro' => 'Não autenticado.'], 401);

        $appId = (int)($req->post['app_id'] ?? 0);
        $stmt = BancoDeDados::pdo()->prepare(
            'SELECT a.domain, v.server_id FROM applications a INNER JOIN vps v ON v.id = a.vps_id
             WHERE a.id = :id AND v.client_id = :c LIMIT 1'
        );
        $stmt->execute([':id' => $appId, ':c' => $clienteId]);
        $app = $stmt->fetch();
        if (!is_array($app)) return Resposta::json(['ok' => false, 'erro' => 'Aplicação não encontrada.'], 404);

        $domain = strtolower(trim((string)($app['domain'] ?? '')));
        if ($domain === '' || !\LRV\App\Services\Seguranca\ValidadorInfra::dominioValido($domain)) {
            return Resposta::json(['ok' => false, 'erro' => 'Esta aplicação não tem um domínio configurado.']);
        }

        try {
            // App em proxy (container): sem webroot -> usa a pasta comum de validação (acme)
            $res = (new \LRV\App\Services\Infra\NginxVhostService())->regerarSSL((int)$app['server_id'], $domain, '');
        } catch (\Throwable $e) {
            return Resposta::json(['ok' => false, 'erro' => $e->getMessage()]);
        }
        if (!empty($res['ok'])) {
            return Resposta::json(['ok' => true, 'mensagem' => 'Certificado SSL regerado para ' . $domain . '. Pode levar alguns segundos para o cadeado aparecer.']);
        }
        $det = trim(implode("\n", array_slice((array)($res['logs'] ?? []), -3)));
        return Resposta::json(['ok' => false, 'erro' => ($res['erro'] ?? 'Não foi possível emitir o certificado. Confira se o domínio aponta para o servidor.') . ($det !== '' ? "\n\n" . mb_substr($det, 0, 600) : '')]);
    }

    public function deletar(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) return Resposta::redirecionar('/cliente/entrar');

        $appId = (int)($req->post['app_id'] ?? 0);
        $apagarArquivos = (int)($req->post['apagar_arquivos'] ?? 0) === 1;
        $apagarBanco = (int)($req->post['apagar_banco'] ?? 0) === 1;

        if ($appId <= 0) return Resposta::texto('ID inválido.', 400);

        $pdo = BancoDeDados::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.id, a.domain, a.deploy_path, a.vps_id, a.database_id, v.server_id,
                    s.ip_address, s.ssh_port, s.ssh_user, s.ssh_password, s.ssh_auth_type, s.ssh_key_id
             FROM applications a
             INNER JOIN vps v ON v.id = a.vps_id
             INNER JOIN servers s ON s.id = v.server_id
             WHERE a.id = :id AND v.client_id = :c LIMIT 1'
        );
        $stmt->execute([':id' => $appId, ':c' => $clienteId]);
        $app = $stmt->fetch();
        if (!is_array($app)) return Resposta::texto('Aplicação não encontrada.', 404);

        // Apagar arquivos do servidor se solicitado
        if ($apagarArquivos) {
            $deployPath = rtrim((string)($app['deploy_path'] ?? ''), '/');
            if ($deployPath !== '' && $deployPath !== '/' && $deployPath !== '/var' && $deployPath !== '/var/www' && strlen($deployPath) > 5) {
                try {
                    $exec = new \LRV\App\Services\Infra\SshExecutor();
                    $host = (string)$app['ip_address'];
                    $port = (int)$app['ssh_port'];
                    $user = (string)$app['ssh_user'];
                    $authType = (string)($app['ssh_auth_type'] ?? 'password');
                    $rmCmd = 'rm -rf ' . escapeshellarg($deployPath);

                    if ($authType === 'password') {
                        $senha = \LRV\App\Services\Infra\SshCrypto::decifrar((string)($app['ssh_password'] ?? ''));
                        $exec->executarComSenha($host, $port, $user, $senha, $rmCmd, 60);
                    } else {
                        $keyPath = \LRV\Core\ConfiguracoesSistema::sshKeyDir() . DIRECTORY_SEPARATOR . (string)($app['ssh_key_id'] ?? '');
                        $exec->executar($host, $port, $user, $keyPath, $rmCmd, 60);
                    }
                } catch (\Throwable) {}
            }
        }

        // Apagar banco de dados vinculado se solicitado
        if ($apagarBanco && !empty($app['database_id'])) {
            $dbId = (int)$app['database_id'];
            try {
                $dbStmt = $pdo->prepare('SELECT db_name, db_user FROM client_databases WHERE id = :id AND client_id = :c LIMIT 1');
                $dbStmt->execute([':id' => $dbId, ':c' => $clienteId]);
                $dbRow = $dbStmt->fetch();
                if (is_array($dbRow)) {
                    $dbName = (string)$dbRow['db_name'];
                    $dbUser = (string)$dbRow['db_user'];
                    // Dropar banco e usuário via SSH + mysql root
                    $rootPass = trim((string)\LRV\Core\Settings::obter('infra.mysql_root_password', ''));
                    if ($rootPass !== '') {
                        $exec = new \LRV\App\Services\Infra\SshExecutor();
                        $host = (string)$app['ip_address'];
                        $port = (int)$app['ssh_port'];
                        $user = (string)$app['ssh_user'];
                        $authType = (string)($app['ssh_auth_type'] ?? 'password');
                        $dropCmd = 'mysql -u root -p' . escapeshellarg($rootPass) . ' -e '
                            . escapeshellarg('DROP DATABASE IF EXISTS `' . $dbName . '`; DROP USER IF EXISTS \'' . $dbUser . '\'@\'localhost\'; DROP USER IF EXISTS \'' . $dbUser . '\'@\'%\'; FLUSH PRIVILEGES;')
                            . ' 2>&1';

                        if ($authType === 'password') {
                            $senha = \LRV\App\Services\Infra\SshCrypto::decifrar((string)($app['ssh_password'] ?? ''));
                            $exec->executarComSenha($host, $port, $user, $senha, $dropCmd, 30);
                        } else {
                            $keyPath = \LRV\Core\ConfiguracoesSistema::sshKeyDir() . DIRECTORY_SEPARATOR . (string)($app['ssh_key_id'] ?? '');
                            $exec->executar($host, $port, $user, $keyPath, $dropCmd, 30);
                        }
                    }
                    // Remover registro do banco
                    $pdo->prepare('DELETE FROM client_databases WHERE id = :id')->execute([':id' => $dbId]);
                }
            } catch (\Throwable) {}
        }

        // Remover vhost Nginx se tinha domínio
        $domain = trim((string)($app['domain'] ?? ''));
        $serverId = (int)($app['server_id'] ?? 0);
        if ($domain !== '' && $serverId > 0) {
            try {
                (new \LRV\App\Services\Infra\NginxVhostService())->removerVhost($serverId, $domain);
            } catch (\Throwable) {}
        }

        // Liberar porta e deletar registro
        $pdo->prepare("DELETE FROM ports WHERE application_id = :id")->execute([':id' => $appId]);
        $pdo->prepare("DELETE FROM applications WHERE id = :id")->execute([':id' => $appId]);

        return Resposta::redirecionar('/cliente/aplicacoes');
    }

    /**
     * AJAX: busca logs do servidor para uma aplicação (PHP-FPM, Nginx, app logs).
     */
    public function logs(Requisicao $req): Resposta
    {
        $clienteId = Auth::clienteId();
        if ($clienteId === null) return Resposta::json(['ok' => false], 401);

        $appId = (int)($req->query['app_id'] ?? 0);
        $tipo = (string)($req->query['tipo'] ?? 'all'); // all, php, nginx, app
        $linhas = min(200, max(20, (int)($req->query['linhas'] ?? 100)));

        $pdo = BancoDeDados::pdo();
        $stmt = $pdo->prepare(
            'SELECT a.container_id, a.type, a.domain, a.port, v.server_id,
                    s.ip_address, s.ssh_port, s.ssh_user, s.ssh_password, s.ssh_auth_type, s.ssh_key_id
             FROM applications a
             JOIN vps v ON v.id = a.vps_id
             JOIN servers s ON s.id = v.server_id
             WHERE a.id = :id AND v.client_id = :c LIMIT 1'
        );
        $stmt->execute([':id' => $appId, ':c' => $clienteId]);
        $app = $stmt->fetch();
        if (!is_array($app)) return Resposta::json(['ok' => false, 'erro' => 'Aplicação não encontrada.'], 404);

        $domain = (string)($app['domain'] ?? '');
        $appType = (string)($app['type'] ?? '');
        $containerId = (string)($app['container_id'] ?? '');

        // Só logs DESTA aplicação. Os logs gerais do servidor (Nginx/PHP-FPM/PM2) têm dados
        // de todos os sites e sistemas do servidor e não podem ser mostrados ao cliente.
        $cmds = [];
        $domainOk = $domain !== '' && \LRV\App\Services\Seguranca\ValidadorInfra::dominioValido($domain);
        if ($tipo === 'all' || $tipo === 'nginx' || $tipo === 'php') {
            if ($domainOk) {
                $vhostLog = str_replace('.', '_', $domain);
                $cmds[] = 'echo "=== NGINX (' . $domain . ') ===" && (tail -' . $linhas . ' ' . escapeshellarg('/var/log/nginx/' . $vhostLog . '.access.log') . ' ' . escapeshellarg('/www/wwwlogs/' . $domain . '.error.log') . ' 2>/dev/null || echo "(vazio)")';
            } else {
                $cmds[] = 'echo "=== NGINX === (configure um domínio para ver os logs do site)"';
            }
        }
        if ($tipo === 'all' || $tipo === 'app') {
            if ($containerId !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]+$/', $containerId) === 1) {
                $cmds[] = 'echo "=== CONTAINER LOGS ===" && docker logs --tail ' . $linhas . ' ' . escapeshellarg($containerId) . ' 2>&1 || echo "(sem container)"';
            }
        }
        if ($cmds === []) {
            $cmds[] = 'echo "(sem logs para mostrar)"';
        }

        $fullCmd = implode(' ; ', $cmds);

        try {
            $exec = new \LRV\App\Services\Infra\SshExecutor();
            $host = (string)($app['ip_address'] ?? '');
            $port = (int)($app['ssh_port'] ?? 22);
            $user = (string)($app['ssh_user'] ?? 'root');
            $authType = (string)($app['ssh_auth_type'] ?? 'password');

            if ($authType === 'password') {
                $senha = \LRV\App\Services\Infra\SshCrypto::decifrar((string)($app['ssh_password'] ?? ''));
                $result = $exec->executarComSenha($host, $port, $user, $senha, $fullCmd, 15);
            } else {
                $keyPath = \LRV\Core\ConfiguracoesSistema::sshKeyDir() . DIRECTORY_SEPARATOR . (string)($app['ssh_key_id'] ?? '');
                $result = $exec->executar($host, $port, $user, $keyPath, $fullCmd, 15);
            }

            $output = (string)($result['saida'] ?? '');
            // Limpar warnings SSH
            $lines = explode("\n", $output);
            $clean = [];
            foreach ($lines as $l) {
                if (str_contains($l, 'Warning: Permanently added')) continue;
                if (str_contains($l, 'known_hosts')) continue;
                $clean[] = $l;
            }

            return Resposta::json(['ok' => true, 'logs' => implode("\n", $clean)]);
        } catch (\Throwable $e) {
            return Resposta::json(['ok' => false, 'erro' => $e->getMessage()]);
        }
    }
}
