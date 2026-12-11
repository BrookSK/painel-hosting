<?php
declare(strict_types=1);
use LRV\Core\View;
use LRV\Core\I18n;

$cliente     = $cliente ?? [];
$vps         = $vps ?? [];
$assinaturas = $assinaturas ?? [];
$planos      = $planos ?? [];
$ok          = (string)($ok ?? ($_GET['ok'] ?? ''));
$erro        = (string)($erro ?? '');
$pageTitle   = I18n::t('eq_cliente.clientes') . ': ' . ($cliente['name'] ?? '');
require __DIR__ . '/../_partials/layout-equipe-inicio.php';

$statusBadge = function(string $s): string {
    return match($s) {
        'active'    => '<span class="badge-new badge-green">' . View::e(I18n::t('eq_cliente.ativa')) . '</span>',
        'suspended' => '<span class="badge-new badge-yellow">' . View::e(I18n::t('eq_cliente.suspensa')) . '</span>',
        'cancelled' => '<span class="badge-new badge-red">' . View::e(I18n::t('eq_cliente.cancelada')) . '</span>',
        default     => '<span class="badge-new badge-gray">' . View::e($s) . '</span>',
    };
};

$vpsBadge = function(string $s): string {
    return match($s) {
        'running'   => '<span class="badge-new badge-green">' . View::e(I18n::t('eq_cliente.ativo')) . '</span>',
        'stopped'   => '<span class="badge-new badge-yellow">' . View::e(I18n::t('eq_cliente.parado')) . '</span>',
        'suspended' => '<span class="badge-new badge-red">' . View::e(I18n::t('eq_cliente.suspenso')) . '</span>',
        default     => '<span class="badge-new badge-gray">' . View::e($s) . '</span>',
    };
};

$iniciais = strtoupper(substr((string)($cliente['name'] ?? 'C'), 0, 1));
$nomePartes = explode(' ', trim((string)($cliente['name'] ?? '')));
if (count($nomePartes) >= 2) {
    $iniciais = strtoupper(substr($nomePartes[0], 0, 1) . substr(end($nomePartes), 0, 1));
}
?>
<!-- Breadcrumb -->
<div style="display:flex;align-items:center;gap:8px;margin-bottom:20px;font-size:13px;">
  <a href="/equipe/clientes" style="color:#94a3b8;">← <?php echo View::e(I18n::t('eq_cliente.clientes')); ?></a>
  <span style="color:#e2e8f0;">/</span>
  <span style="color:#475569;"><?php echo View::e((string)($cliente['name'] ?? '')); ?></span>
</div>

<?php if ($ok === 'assinatura_criada'): ?>
  <div class="sucesso" style="margin-bottom:16px;"><?php echo View::e(I18n::t('eq_cliente.assinatura_criada')); ?></div>
<?php endif; ?>
<?php if ($ok === 'link_gerado'): ?>
  <div class="sucesso" style="margin-bottom:16px;">Link de pagamento gerado com sucesso. Copie o link abaixo e envie ao cliente.</div>
<?php endif; ?>
<?php
$erroMsg = match ($erro) {
    'link_dados' => 'Dados inválidos para gerar o link.',
    'link_falha' => 'Não foi possível gerar o link de pagamento.',
    'link_data' => 'Data de vencimento inválida (deve ser hoje ou futura).',
    '' => '',
    default => $erro,
};
?>
<?php if ($erroMsg !== ''): ?>
  <div class="erro" style="margin-bottom:16px;"><?php echo View::e($erroMsg); ?></div>
<?php endif; ?>
<?php if ($ok !== '' && !in_array($ok, ['assinatura_criada', 'link_gerado'], true)): ?>
  <div class="sucesso" style="margin-bottom:16px;"><?php echo View::e($ok); ?></div>
<?php endif; ?>
<?php
$delStatus  = trim((string)($cliente['deletion_status'] ?? ''));
$inativo    = ($cliente['disabled_at'] ?? null) !== null;
// Exclusão "presa" há mais de 2h (worker caiu): trata como falha para permitir nova tentativa
if (in_array($delStatus, ['pending', 'running'], true)
    && strtotime((string)($cliente['deletion_requested_at'] ?? 'now')) < time() - 7200) {
    $delStatus = 'failed';
    $cliente['deletion_error'] = 'A exclusão não terminou em 2 horas (o processamento em segundo plano pode ter parado). Verifique a fila de jobs e tente de novo.';
}
?>
<?php if (in_array($delStatus, ['pending', 'running'], true)): ?>
  <div class="erro" style="margin-bottom:16px;background:#fef2f2;">
    <strong>Exclusão em andamento.</strong> O cliente já está bloqueado. O sistema está cancelando cobranças, removendo servidores e apagando os dados. Atualize a página em alguns minutos; quando terminar, o cliente some da lista.
  </div>
<?php elseif ($delStatus === 'failed'): ?>
  <div class="erro" style="margin-bottom:16px;">
    <strong>A exclusão parou no meio.</strong> Nenhum registro foi apagado do banco ainda, para não deixar nada órfão no servidor. Motivo:
    <pre style="white-space:pre-wrap;font-size:12px;margin:8px 0 0;"><?php echo View::e((string)($cliente['deletion_error'] ?? '')); ?></pre>
    Resolva o problema e clique em "Deletar cliente" de novo para tentar outra vez, ou em "Reativar cliente" para desistir.
  </div>
<?php elseif ($inativo): ?>
  <div class="erro" style="margin-bottom:16px;background:#fffbeb;color:#92400e;border-color:#fde68a;">
    <strong>Cliente inativo</strong> desde <?php echo View::e(date('d/m/Y H:i', strtotime((string)$cliente['disabled_at']))); ?>.
    Não consegue entrar no painel nem usar a API, e as VPS foram suspensas.
    <?php if (trim((string)($cliente['disabled_reason'] ?? '')) !== ''): ?>
      Motivo: <?php echo View::e((string)$cliente['disabled_reason']); ?>
    <?php endif; ?>
  </div>
<?php endif; ?>

<!-- Header do cliente -->
<div class="card-new" style="margin-bottom:16px;">
  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
    <div style="display:flex;align-items:center;gap:14px;">
      <div style="width:52px;height:52px;border-radius:50%;background:linear-gradient(135deg,#6366f1,#8b5cf6);display:flex;align-items:center;justify-content:center;font-size:18px;font-weight:700;color:#fff;flex-shrink:0;">
        <?php echo View::e($iniciais); ?>
      </div>
      <div>
        <div style="font-size:18px;font-weight:700;color:#0f172a;line-height:1.2;"><?php echo View::e((string)($cliente['name'] ?? '')); ?></div>
        <div style="font-size:13px;color:#64748b;margin-top:2px;"><?php echo View::e((string)($cliente['email'] ?? '')); ?></div>
        <div style="display:flex;gap:6px;margin-top:6px;flex-wrap:wrap;">
          <span class="badge-new badge-blue"><?php echo count($vps); ?> VPS</span>
          <span class="badge-new badge-<?php echo count(array_filter($assinaturas, fn($s) => ($s['status']??'') === 'active')) > 0 ? 'green' : 'gray'; ?>">
            <?php echo count(array_filter($assinaturas, fn($s) => ($s['status']??'') === 'active')); ?> <?php echo View::e(I18n::t('eq_cliente.assinaturas_ativas')); ?>
          </span>
          <?php if (!empty($cliente['is_tester'])): ?>
            <span class="badge-new" style="background:#fef3c7;color:#92400e;"><svg xmlns="http://www.w3.org/2000/svg" style="width:18px;height:18px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 2l6 0"/><path d="M12 11l0-9"/><path d="M6 18a6 6 0 0 0 12 0L12 8 6 18z"/></svg> Tester</span>
          <?php endif; ?>
          <?php if (!empty($cliente['is_managed'])): ?>
            <span class="badge-new" style="background:#dbeafe;color:#1e40af;"><svg xmlns="http://www.w3.org/2000/svg" style="width:14px;height:14px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg> Gerenciado</span>
          <?php endif; ?>
          <?php if (!empty($cliente['managed_show_all_tabs'])): ?>
            <span class="badge-new" style="background:#ede9fe;color:#6b21a8;">📑 Todas as abas</span>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
      <a href="/equipe/clientes/editar?id=<?php echo (int)$cliente['id']; ?>" class="botao sec sm"><?php echo View::e(I18n::t('eq_cliente.editar_dados')); ?></a>
      <form method="post" action="/equipe/clientes/impersonar" style="display:inline;" onsubmit="return confirm('Logar como este cliente?')">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <button class="botao sm" type="submit" style="background:#6366f1;"><svg xmlns="http://www.w3.org/2000/svg" style="width:18px;height:18px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg> Logar como cliente</button>
      </form>
      <form method="post" action="/equipe/clientes/salvar" style="display:inline;">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <input type="hidden" name="toggle_managed" value="1" />
        <button class="botao sm <?php echo !empty($cliente['is_managed']) ? 'ghost' : ''; ?>" type="submit" style="<?php echo !empty($cliente['is_managed']) ? '' : 'background:#0ea5e9;'; ?>">
          <?php echo !empty($cliente['is_managed']) ? '✕ Remover gerenciado' : '<svg xmlns="http://www.w3.org/2000/svg" style="width:14px;height:14px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.7 6.3a1 1 0 0 0 0 1.4l1.6 1.6a1 1 0 0 0 1.4 0l3.77-3.77a6 6 0 0 1-7.94 7.94l-6.91 6.91a2.12 2.12 0 0 1-3-3l6.91-6.91a6 6 0 0 1 7.94-7.94l-3.76 3.76z"/></svg> Marcar como gerenciado'; ?>
        </button>
      </form>
      <?php if (!empty($cliente['is_managed'])): ?>
      <form method="post" action="/equipe/clientes/salvar" style="display:inline;">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <input type="hidden" name="toggle_managed_show_all_tabs" value="1" />
        <button class="botao sm <?php echo !empty($cliente['managed_show_all_tabs']) ? 'ghost' : ''; ?>" type="submit" style="<?php echo !empty($cliente['managed_show_all_tabs']) ? '' : 'background:#8b5cf6;'; ?>">
          <?php echo !empty($cliente['managed_show_all_tabs']) ? '✕ Ocultar abas extras' : '📑 Mostrar todas as abas'; ?>
        </button>
      </form>
      <?php endif; ?>
      <form method="post" action="/equipe/clientes/salvar" style="display:inline;">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <input type="hidden" name="toggle_tester" value="1" />
        <button class="botao sm <?php echo !empty($cliente['is_tester']) ? 'ghost' : ''; ?>" type="submit" style="<?php echo !empty($cliente['is_tester']) ? '' : 'background:#f59e0b;'; ?>">
          <?php echo !empty($cliente['is_tester']) ? '✕ Remover tester' : '<svg xmlns="http://www.w3.org/2000/svg" style="width:18px;height:18px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 2l6 0"/><path d="M12 11l0-9"/><path d="M6 18a6 6 0 0 0 12 0L12 8 6 18z"/></svg> Marcar como tester'; ?>
        </button>
      </form>
      <?php $apiProv = !empty($cliente['api_provisioning_enabled']); $hostAcc = !empty($cliente['host_access_enabled']); ?>
      <form method="post" action="/equipe/clientes/salvar" style="display:inline;" onsubmit="return confirm('<?php echo $apiProv ? 'Bloquear' : 'Liberar'; ?> a criação de servidores, clientes e recursos pela API para esta conta?<?php echo $apiProv ? '' : '\n\nSó libere para parceiros de confiança: a API cria recursos sem passar pelo pagamento.'; ?>')">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <input type="hidden" name="toggle_api_provisioning" value="1" />
        <button class="botao sm <?php echo $apiProv ? 'ghost' : ''; ?>" type="submit" style="<?php echo $apiProv ? '' : 'background:#475569;'; ?>">
          <?php echo $apiProv ? '✕ Bloquear provisionamento via API' : 'Liberar provisionamento via API'; ?>
        </button>
      </form>
      <form method="post" action="/equipe/clientes/salvar" style="display:inline;" onsubmit="return confirm('<?php echo $hostAcc ? 'Bloquear' : 'Liberar'; ?> o acesso ao servidor (Git Deploy, console, cron e arquivos direto no servidor)?<?php echo $hostAcc ? '' : '\n\nATENÇÃO: esses recursos rodam comandos direto no servidor compartilhado. Só libere para clientes de confiança.'; ?>')">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <input type="hidden" name="toggle_host_access" value="1" />
        <button class="botao sm <?php echo $hostAcc ? 'ghost' : ''; ?>" type="submit" style="<?php echo $hostAcc ? '' : 'background:#475569;'; ?>">
          <?php echo $hostAcc ? '✕ Bloquear acesso ao servidor' : 'Liberar acesso ao servidor (Git Deploy)'; ?>
        </button>
      </form>
      <form method="post" action="/equipe/clientes/ocultar" style="display:inline;">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <button class="botao ghost sm" type="submit">
          <?php echo ($cliente['hidden_at'] ?? null) !== null ? '<svg xmlns="http://www.w3.org/2000/svg" style="width:14px;height:14px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg> Mostrar cliente' : '<svg xmlns="http://www.w3.org/2000/svg" style="width:14px;height:14px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg> Ocultar cliente'; ?>
        </button>
      </form>
      <?php if (!in_array($delStatus, ['pending', 'running'], true)): ?>
      <?php if ($inativo || $delStatus === 'failed'): ?>
      <form method="post" action="/equipe/clientes/reativar" style="display:inline;" onsubmit="return confirm('Reativar este cliente? Ele volta a acessar o painel e a API, e as VPS com pagamento em dia são religadas.')">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <button class="botao sm" type="submit" style="background:#16a34a;">Reativar cliente</button>
      </form>
      <?php else: ?>
      <form method="post" action="/equipe/clientes/inativar" style="display:inline;" onsubmit="var m=prompt('Inativar este cliente? Ele perde o acesso ao painel e à API e as VPS são suspensas (nada é apagado, a cobrança não muda).\n\nMotivo (opcional):','');if(m===null)return false;this.motivo.value=m;return true;">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <input type="hidden" name="motivo" value="" />
        <button class="botao sm" type="submit" style="background:#d97706;">Inativar cliente</button>
      </form>
      <?php endif; ?>
      <form method="post" action="/equipe/clientes/deletar" style="display:inline;" onsubmit="return confirm('ATENÇÃO: isso apaga o cliente e TUDO dele, sem volta:\n\n• cancela as assinaturas no Asaas/Stripe\n• remove as VPS, aplicações, bancos de dados e e-mails do servidor\n• apaga os arquivos e backups\n• apaga todos os registros do painel\n\nOs logs de auditoria são mantidos. Continuar?')">
        <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
        <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
        <button class="botao danger sm" type="submit"><svg xmlns="http://www.w3.org/2000/svg" style="width:14px;height:14px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg> Deletar cliente</button>
      </form>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Grid: dados cadastrais + ações -->
<div class="grid" style="margin-bottom:16px;">
  <div class="card-new">
    <div class="card-new-title"><?php echo View::e(I18n::t('eq_cliente.dados_cadastrais')); ?></div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:12px;">
      <div>
        <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;margin-bottom:3px;"><?php echo View::e(I18n::t('eq_cliente.telefone')); ?></div>
        <div style="font-size:14px;color:#0f172a;"><?php echo View::e((string)($cliente['phone'] ?? '—')); ?></div>
      </div>
      <div>
        <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;margin-bottom:3px;"><?php echo View::e(I18n::t('eq_cliente.celular')); ?></div>
        <div style="font-size:14px;color:#0f172a;"><?php echo View::e((string)($cliente['mobile_phone'] ?? '—')); ?></div>
      </div>
      <div>
        <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;margin-bottom:3px;"><?php echo View::e(I18n::t('eq_cliente.cpf_cnpj')); ?></div>
        <div style="font-size:14px;color:#0f172a;"><?php echo View::e((string)($cliente['cpf_cnpj'] ?? '—')); ?></div>
      </div>
      <div>
        <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;margin-bottom:3px;"><?php echo View::e(I18n::t('eq_cliente.cadastro')); ?></div>
        <div style="font-size:14px;color:#0f172a;"><?php echo View::e(date('d/m/Y H:i', strtotime((string)($cliente['created_at'] ?? 'now')))); ?></div>
      </div>
      <div>
        <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;margin-bottom:3px;">ID</div>
        <div style="font-size:14px;color:#94a3b8;">#<?php echo (int)$cliente['id']; ?></div>
      </div>
    </div>
    <?php
    $temEndereco = !empty($cliente['address_street']) || !empty($cliente['address_city']);
    if ($temEndereco):
      $endLine1 = trim(($cliente['address_street'] ?? '') . ($cliente['address_number'] ? ', ' . $cliente['address_number'] : '') . ($cliente['address_complement'] ? ' ' . $cliente['address_complement'] : ''));
      $endLine2 = trim(($cliente['address_district'] ? $cliente['address_district'] . ' — ' : '') . ($cliente['address_city'] ?? '') . ($cliente['address_state'] ? '/' . $cliente['address_state'] : ''));
    ?>
    <div style="margin-top:14px;padding-top:14px;border-top:1px solid #f1f5f9;">
      <div style="font-size:11px;color:#94a3b8;text-transform:uppercase;letter-spacing:.05em;margin-bottom:6px;"><?php echo View::e(I18n::t('eq_cliente.endereco')); ?></div>
      <div style="font-size:14px;color:#0f172a;line-height:1.6;">
        <?php if ($endLine1): ?><?php echo View::e($endLine1); ?><br><?php endif; ?>
        <?php if ($endLine2): ?><?php echo View::e($endLine2); ?><br><?php endif; ?>
        <?php if (!empty($cliente['address_zip'])): ?>CEP <?php echo View::e((string)$cliente['address_zip']); ?><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <!-- Isentar de cobrança (parceria/cortesia) -->
  <div class="card-new">
    <div class="card-new-title">Isentar de cobrança</div>
    <?php foreach (['flash_success' => '#16a34a', 'flash_error' => '#dc2626'] as $_fk => $_fc): if (!empty($_SESSION[$_fk])): ?>
      <p style="font-size:13px;color:<?php echo $_fc; ?>;margin-bottom:8px;"><?php echo View::e((string)$_SESSION[$_fk]); unset($_SESSION[$_fk]); ?></p>
    <?php endif; endforeach; ?>
    <p style="font-size:12px;color:#64748b;margin-bottom:10px;">Para parceria ou cortesia. Cancela as cobranças recorrentes no Asaas/Stripe, mantém as assinaturas e as VPS ativas, para de gerar boletos e impede a suspensão por falta de pagamento. Se alguma VPS estiver suspensa por pagamento, ela é religada.</p>
    <form method="POST" action="/equipe/clientes/isentar-cobranca" onsubmit="return confirm('Isentar este cliente de cobrança?\n\nAs cobranças recorrentes serão canceladas no gateway e ele não receberá mais boletos. Para voltar a cobrar, será preciso criar uma nova assinatura paga.')">
      <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
      <input type="hidden" name="client_id" value="<?php echo (int)$cliente['id']; ?>" />
      <button type="submit" class="botao" style="width:100%;background:#0ea5e9;">Isentar de cobrança</button>
    </form>
  </div>

  <!-- Assinar plano -->
  <?php if (!empty($planos)): ?>
  <div class="card-new">
    <div class="card-new-title"><svg xmlns="http://www.w3.org/2000/svg" style="width:18px;height:18px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 12 20 22 4 22 4 12"/><rect x="2" y="7" width="20" height="5"/><line x1="12" y1="22" x2="12" y2="7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/></svg> Dar plano grátis</div>
    <p style="font-size:12px;color:#64748b;margin-bottom:10px;">Atribui um plano ao cliente sem cobrança. Cria a VPS e a assinatura como ativa.</p>
    <form method="POST" action="/equipe/clientes/assinar-plano" style="margin-top:8px;" onsubmit="return confirm('Dar este plano gratuitamente para o cliente?')">
      <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
      <input type="hidden" name="client_id" value="<?php echo (int)$cliente['id']; ?>" />
      <label style="display:block;font-size:13px;font-weight:500;color:#475569;margin-bottom:6px;"><?php echo View::e(I18n::t('eq_cliente.plano')); ?></label>
      <select name="plan_id" class="input" required style="margin-bottom:10px;">
        <option value="">Selecione o plano...</option>
        <?php foreach ($planos as $pl): ?>
          <option value="<?php echo (int)$pl['id']; ?>">
            <?php if (!empty($pl['client_id'])): ?><svg xmlns="http://www.w3.org/2000/svg" style="width:18px;height:18px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg> <?php endif; ?><?php echo View::e((string)$pl['name']); ?> — <?php echo (int)($pl['cpu'] ?? 0); ?> vCPU / <?php echo round((int)($pl['ram'] ?? 0) / 1024); ?>GB RAM / <?php echo round((int)($pl['storage'] ?? 0) / 1024); ?>GB SSD — <?php echo View::e(I18n::precoPlano($pl)); ?>/<?php echo View::e(I18n::t('assinaturas.mes')); ?><?php if (!empty($pl['client_id'])): ?> (exclusivo)<?php endif; ?>
          </option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="botao" style="width:100%;background:#16a34a;"><svg xmlns="http://www.w3.org/2000/svg" style="width:18px;height:18px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 12 20 22 4 22 4 12"/><rect x="2" y="7" width="20" height="5"/><line x1="12" y1="22" x2="12" y2="7"/><path d="M12 7H7.5a2.5 2.5 0 0 1 0-5C11 2 12 7 12 7z"/><path d="M12 7h4.5a2.5 2.5 0 0 0 0-5C13 2 12 7 12 7z"/></svg> Dar plano grátis</button>
    </form>
  </div>
  <?php endif; ?>

  <!-- Gerar link de pagamento -->
  <div class="card-new">
    <div class="card-new-title"><svg xmlns="http://www.w3.org/2000/svg" style="width:18px;height:18px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg> Gerar link de pagamento</div>
    <p style="font-size:12px;color:#64748b;margin-bottom:10px;">Cria um link público para o cliente pagar sem precisar entrar no painel. Ele escolhe cartão, boleto ou PIX e paga direto.</p>

    <?php if (!empty($linkPagamento)): ?>
    <div style="background:#ecfdf5;border:1px solid #10b981;border-radius:8px;padding:12px;margin-bottom:12px;">
      <div style="font-size:12px;font-weight:600;color:#065f46;margin-bottom:6px;">Link gerado — copie e envie ao cliente:</div>
      <input id="payLinkInput" class="input" type="text" readonly value="<?php echo View::e($linkPagamento); ?>" onclick="this.select()" style="font-size:12px;font-family:monospace;" />
      <button type="button" class="botao sm" style="margin-top:8px;" onclick="(function(){var i=document.getElementById('payLinkInput');i.select();navigator.clipboard.writeText(i.value);var b=event.target;b.textContent='Copiado!';setTimeout(function(){b.textContent='Copiar link';},2000);})()">Copiar link</button>
    </div>
    <?php endif; ?>

    <?php if (!empty($planos)): ?>
    <form method="POST" action="/equipe/clientes/gerar-link-pagamento" style="margin-top:8px;">
      <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
      <input type="hidden" name="client_id" value="<?php echo (int)$cliente['id']; ?>" />
      <label style="display:block;font-size:13px;font-weight:500;color:#475569;margin-bottom:6px;"><?php echo View::e(I18n::t('eq_cliente.plano')); ?></label>
      <select name="plan_id" class="input" required style="margin-bottom:10px;">
        <option value="">Selecione o plano...</option>
        <?php foreach ($planos as $pl): ?>
          <option value="<?php echo (int)$pl['id']; ?>"><?php echo View::e((string)$pl['name']); ?> — <?php echo (int)($pl['cpu'] ?? 0); ?> vCPU / <?php echo round((int)($pl['ram'] ?? 0) / 1024); ?>GB RAM / <?php echo round((int)($pl['storage'] ?? 0) / 1024); ?>GB SSD — <?php echo View::e(I18n::precoPlano($pl)); ?>/<?php echo View::e(I18n::t('assinaturas.mes')); ?></option>
        <?php endforeach; ?>
      </select>
      <div style="display:flex;gap:10px;margin-bottom:10px;">
        <div style="flex:1;">
          <label style="display:block;font-size:13px;font-weight:500;color:#475569;margin-bottom:6px;">Moeda / forma</label>
          <select name="currency" class="input">
            <option value="BRL">BRL — cartão, boleto ou PIX (Asaas)</option>
            <option value="USD">USD — cartão (Stripe)</option>
          </select>
        </div>
        <div style="flex:1;">
          <label style="display:block;font-size:13px;font-weight:500;color:#475569;margin-bottom:6px;">Período</label>
          <select name="periodo" class="input">
            <option value="1">Mensal</option>
            <option value="12">Anual</option>
          </select>
        </div>
      </div>
      <div style="margin-bottom:10px;">
        <label style="display:block;font-size:13px;font-weight:500;color:#475569;margin-bottom:6px;">Vencimento do 1º pagamento <span style="font-weight:400;color:#94a3b8;">(opcional)</span></label>
        <input type="date" name="first_due_date" class="input" min="<?php echo date('Y-m-d'); ?>" />
        <p style="font-size:12px;color:#64748b;margin-top:4px;">Data limite para o cliente pagar a primeira cobrança (BRL/Asaas). Em branco = vence no dia seguinte.</p>
      </div>
      <button type="submit" class="botao" style="width:100%;"><svg xmlns="http://www.w3.org/2000/svg" style="width:16px;height:16px;vertical-align:middle;" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg> Gerar link</button>
    </form>
    <?php endif; ?>
  </div>
</div>

<!-- VPS -->
<div class="card-new" style="margin-bottom:16px;padding:0;overflow:auto;">
  <div style="padding:16px 16px 0;display:flex;justify-content:space-between;align-items:center;">
    <div class="card-new-title" style="margin:0;"><?php echo View::e(I18n::t('eq_cliente.vps')); ?> <span style="font-weight:400;color:#94a3b8;font-size:13px;">(<?php echo count($vps); ?>)</span></div>
  </div>
  <table style="width:100%;border-collapse:collapse;font-size:13px;margin-top:12px;">
    <thead>
      <tr style="background:#f8fafc;border-bottom:2px solid #e2e8f0;">
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;">#</th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('eq_cliente.container')); ?></th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('eq_cliente.cpu_ram_disco')); ?></th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('eq_cliente.plano')); ?></th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('geral.status')); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($vps)): ?>
        <tr><td colspan="5" style="padding:30px;text-align:center;color:#94a3b8;"><?php echo View::e(I18n::t('eq_cliente.nenhum_vps')); ?></td></tr>
      <?php else: ?>
        <?php foreach ($vps as $v): ?>
          <tr style="border-bottom:1px solid #f1f5f9;">
            <td style="padding:10px 16px;color:#94a3b8;font-size:12px;">#<?php echo (int)$v['id']; ?></td>
            <td style="padding:10px 16px;font-weight:500;color:#0f172a;font-family:monospace;font-size:12px;"><?php echo View::e((string)($v['container_id'] ?? '—')); ?></td>
            <td style="padding:10px 16px;color:#475569;"><?php echo (int)($v['cpu']??0); ?> vCPU / <?php echo round((int)($v['ram']??0)/1024,1); ?> GB / <?php echo round((int)($v['storage']??0)/1024,1); ?> GB</td>
            <td style="padding:10px 16px;color:#475569;"><?php echo View::e((string)($v['plan_name'] ?? '—')); ?></td>
            <td style="padding:10px 16px;"><?php echo $vpsBadge((string)($v['status'] ?? '')); ?></td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- Assinaturas -->
<div class="card-new" style="padding:0;overflow:auto;">
  <div style="padding:16px 16px 0;display:flex;justify-content:space-between;align-items:center;">
    <div class="card-new-title" style="margin:0;"><?php echo View::e(I18n::t('eq_cliente.assinaturas')); ?> <span style="font-weight:400;color:#94a3b8;font-size:13px;">(<?php echo count($assinaturas); ?>)</span></div>
  </div>
  <table style="width:100%;border-collapse:collapse;font-size:13px;margin-top:12px;">
    <thead>
      <tr style="background:#f8fafc;border-bottom:2px solid #e2e8f0;">
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;">#</th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('eq_cliente.plano')); ?></th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('eq_cliente.valor_mes')); ?></th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('eq_cliente.prox_vencimento')); ?></th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('geral.status')); ?></th>
        <th style="padding:10px 16px;text-align:left;font-weight:600;color:#475569;"><?php echo View::e(I18n::t('eq_cliente.criada')); ?></th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($assinaturas)): ?>
        <tr><td colspan="6" style="padding:30px;text-align:center;color:#94a3b8;"><?php echo View::e(I18n::t('eq_cliente.nenhuma_assinatura')); ?></td></tr>
      <?php else: ?>
        <?php foreach ($assinaturas as $sub): ?>
          <tr style="border-bottom:1px solid #f1f5f9;">
            <td style="padding:10px 16px;color:#94a3b8;font-size:12px;">#<?php echo (int)$sub['id']; ?></td>
            <td style="padding:10px 16px;font-weight:500;color:#0f172a;"><?php echo View::e((string)($sub['plan_name'] ?? '—')); ?></td>
            <td style="padding:10px 16px;color:#475569;"><?php echo View::e(I18n::precoPlano($sub)); ?></td>
            <td style="padding:10px 16px;color:#475569;">
              <?php echo $sub['next_due_date'] ? View::e(date('d/m/Y', strtotime((string)$sub['next_due_date']))) : '—'; ?>
            </td>
            <td style="padding:10px 16px;"><?php echo $statusBadge((string)($sub['status'] ?? '')); ?></td>
            <td style="padding:10px 16px;color:#94a3b8;font-size:12px;">
              <?php echo View::e(date('d/m/Y', strtotime((string)($sub['created_at'] ?? 'now')))); ?>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>

<!-- Raízes extras de backup liberadas para o cliente -->
<?php
$raizesAtuais = json_decode((string)($cliente['backup_extra_roots'] ?? ''), true);
$raizesAtuais = is_array($raizesAtuais) ? implode("\n", array_filter($raizesAtuais, 'is_string')) : '';
?>
<div class="card-new" style="margin-top:16px;">
  <div class="card-new-title">Pastas liberadas para backup</div>
  <p class="texto" style="font-size:12px;margin:4px 0 8px;">Uma pasta por linha, em /var/www ou /www/wwwroot (ex.: /var/www/central-rz-dados). Aceita {cliente_id}. O cliente poderá incluir essas pastas (e subpastas) no backup das VPS dele. As pastas dos Git Deploys do cliente já são liberadas automaticamente.</p>
  <form method="post" action="/equipe/clientes/backup-raizes">
    <input type="hidden" name="_csrf" value="<?php echo View::e(\LRV\Core\Csrf::token()); ?>" />
    <input type="hidden" name="id" value="<?php echo (int)$cliente['id']; ?>" />
    <textarea class="input" name="raizes" rows="4" style="width:100%;font-family:monospace;font-size:12px;"><?php echo View::e($raizesAtuais); ?></textarea>
    <button class="botao sm" type="submit" style="margin-top:8px;">Salvar pastas</button>
  </form>
</div>

<?php require __DIR__ . '/../_partials/layout-equipe-fim.php'; ?>
