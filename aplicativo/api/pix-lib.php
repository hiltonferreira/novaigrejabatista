<?php
// Pix com confirmação automática das contribuições (pedido de Hilton, 28/11/2026).
// Cada contribuição ganha um Pix próprio (cobrança com txid). O app pergunta ao servidor se ele já foi pago
// enquanto a tela do Pix está aberta, e o servidor pergunta ao banco. Quem fecha o app é conferido pelo pix-conferir.php (Cron).
//
// Modos (chave 'pix' do config.php privado, nunca no Git):
//   sem 'pix' ou modo desconhecido -> 'desligado': o app continua com o Pix da chave CNPJ e o botão "Já fiz o Pix".
//   'simulado' -> só no ambiente de teste (/app-teste/ ou servidor local): Pix fictício e botão "Simular pagamento".
//   'sicoob'   -> API Pix do Sicoob (conta da igreja). Exige certificado e-CNPJ A1 da igreja e o client_id do Portal Developers.
//      'pix' => ['modo' => 'sicoob', 'client_id' => '...', 'chave' => '40518758000130',
//                'certificado' => '/home/novaigre/nib-app-privado/pix/certificado.pem',
//                'chave_privada' => '/home/novaigre/nib-app-privado/pix/chave.pem', 'senha_chave' => '']
// O Sicoob usa OAuth2 (client credentials) com TLS mútuo: o certificado vai em toda chamada.
// O servidor só faz chamadas de saída; não precisa receber aviso (webhook) do banco.
declare(strict_types=1);
if (!defined('NIB_APP_RUNTIME')) { http_response_code(404); exit; }

const NIB_PIX_VALIDADE = 1800; // segundos (30 minutos) para pagar cada Pix
const NIB_PIX_TIPOS = ['Dízimo' => 'Dizimo', 'Oferta' => 'Oferta', 'Campanha' => 'Obra do templo'];
const NIB_PIX_CONSULTA_SEG = 3; // no máximo uma pergunta ao banco a cada 3 s por Pix
const NIB_PIX_IGREJA = ['chave' => '40518758000130', 'nome' => 'NOVA IGREJA BATISTA', 'cidade' => 'ARIQUEMES'];

function nib_pix_cfg(): array { $c = nib_config()['pix'] ?? null; return is_array($c) ? $c : []; }
function nib_pix_modo(): string {
  $c = nib_pix_cfg(); $m = (string)($c['modo'] ?? '');
  if ($m === 'sicoob' && !empty($c['client_id']) && !empty($c['certificado']) && !empty($c['chave_privada'])) return 'sicoob';
  // Simulado nunca vale no app oficial: só no teste ou no servidor local dos testes automáticos.
  if ($m === 'simulado' && (nib_ambiente_teste() || PHP_SAPI === 'cli-server' || PHP_SAPI === 'cli')) return 'simulado';
  return 'desligado';
}

// txid: 26 a 35 letras/números (regra do Banco Central). "NIB" + 29 aleatórios.
function nib_pix_novo_txid(): string {
  $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $t = 'NIB';
  for ($i = 0; $i < 29; $i++) $t .= $abc[random_int(0, strlen($abc) - 1)];
  return $t;
}
function nib_pix_txid_ok($t): bool { return is_string($t) && (bool)preg_match('/^[A-Za-z0-9]{26,35}$/', $t); }

// BR Code (copia e cola) estático, igual ao pix.js. Usado só no modo simulado.
function nib_pix_brcode(float $valor, string $txid, string $descricao): string {
  $f = fn(string $id, string $v) => $id . str_pad((string)strlen($v), 2, '0', STR_PAD_LEFT) . $v;
  $conta = $f('00', 'br.gov.bcb.pix') . $f('01', NIB_PIX_IGREJA['chave']) . ($descricao !== '' ? $f('02', $descricao) : '');
  $p = $f('00', '01') . $f('26', $conta) . $f('52', '0000') . $f('53', '986') . $f('54', number_format($valor, 2, '.', ''))
     . $f('58', 'BR') . $f('59', NIB_PIX_IGREJA['nome']) . $f('60', NIB_PIX_IGREJA['cidade']) . $f('62', $f('05', substr($txid, 0, 25))) . '6304';
  $crc = 0xFFFF;
  for ($i = 0; $i < strlen($p); $i++) { $crc ^= ord($p[$i]) << 8; for ($b = 0; $b < 8; $b++) $crc = ($crc & 0x8000) ? (($crc << 1) ^ 0x1021) & 0xFFFF : ($crc << 1) & 0xFFFF; }
  return $p . strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

// ---------- Sicoob ----------
function nib_pix_curl(string $metodo, string $url, array $cab, ?string $corpo): array {
  $c = nib_pix_cfg();
  $h = curl_init($url);
  curl_setopt_array($h, [CURLOPT_CUSTOMREQUEST => $metodo, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_HTTPHEADER => $cab, CURLOPT_SSLCERT => (string)$c['certificado'], CURLOPT_SSLKEY => (string)$c['chave_privada']]);
  if (!empty($c['senha_chave'])) curl_setopt($h, CURLOPT_KEYPASSWD, (string)$c['senha_chave']);
  if ($corpo !== null) curl_setopt($h, CURLOPT_POSTFIELDS, $corpo);
  $r = curl_exec($h); $st = (int)curl_getinfo($h, CURLINFO_RESPONSE_CODE); $err = curl_error($h); curl_close($h);
  if ($r === false) throw new RuntimeException('Sicoob sem resposta: ' . $err);
  $d = json_decode((string)$r, true);
  return [$st, is_array($d) ? $d : []];
}
function nib_pix_ajuste(PDO $db, string $k): ?string { $q = $db->prepare('SELECT valor FROM nib_ajustes WHERE chave = ?'); $q->execute([$k]); $v = $q->fetchColumn(); return $v === false ? null : (string)$v; }
function nib_pix_token(PDO $db): string {
  $guardado = json_decode((string)nib_pix_ajuste($db, 'pix_token'), true);
  if (is_array($guardado) && ($guardado['ate'] ?? 0) > time() + 30) return (string)$guardado['t'];
  $c = nib_pix_cfg();
  [$st, $d] = nib_pix_curl('POST', (string)($c['auth_url'] ?? 'https://auth.sicoob.com.br/auth/realms/cooperado/protocol/openid-connect/token'),
    ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'client_credentials', 'client_id' => (string)$c['client_id'], 'scope' => 'cob.read cob.write pix.read']));
  if ($st !== 200 || empty($d['access_token'])) throw new RuntimeException('Sicoob recusou o acesso (HTTP ' . $st . ').');
  $db->prepare('INSERT INTO nib_ajustes (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)')
    ->execute(['pix_token', json_encode(['t' => $d['access_token'], 'ate' => time() + (int)($d['expires_in'] ?? 300)])]);
  return (string)$d['access_token'];
}
function nib_pix_sicoob(PDO $db, string $metodo, string $caminho, ?array $corpo = null): array {
  $c = nib_pix_cfg();
  $url = rtrim((string)($c['api_url'] ?? 'https://api.sicoob.com.br/pix/api/v2'), '/') . $caminho;
  $cab = ['Authorization: Bearer ' . nib_pix_token($db), 'client_id: ' . $c['client_id'], 'Accept: application/json'];
  if ($corpo !== null) $cab[] = 'Content-Type: application/json';
  return nib_pix_curl($metodo, $url, $cab, $corpo === null ? null : json_encode($corpo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// ---------- Cobranças ----------
function nib_pix_criar(PDO $db, ?int $pessoa, string $tipo, float $valor): array {
  $txid = nib_pix_novo_txid(); $modo = nib_pix_modo(); $desc = NIB_PIX_TIPOS[$tipo];
  if ($modo === 'sicoob') {
    $c = nib_pix_cfg();
    [$st, $d] = nib_pix_sicoob($db, 'PUT', '/cob/' . $txid, ['calendario' => ['expiracao' => NIB_PIX_VALIDADE], 'valor' => ['original' => number_format($valor, 2, '.', '')],
      'chave' => (string)($c['chave'] ?? NIB_PIX_IGREJA['chave']), 'solicitacaoPagador' => $desc . ' - Nova Igreja Batista']);
    $codigo = (string)($d['pixCopiaECola'] ?? $d['brcode'] ?? '');
    if ($st < 200 || $st >= 300 || $codigo === '') throw new RuntimeException('Sicoob não criou o Pix (HTTP ' . $st . ').');
  } else {
    $codigo = nib_pix_brcode($valor, $txid, 'TESTE ' . $desc);
  }
  $agora = nib_agora();
  $db->prepare('INSERT INTO nib_pix (txid, pessoa_id, tipo, valor, status, codigo, modo, criado_em, expira_em) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([$txid, $pessoa, $tipo, number_format($valor, 2, '.', ''), 'ativa', $codigo, $modo, $agora, nib_em('+' . NIB_PIX_VALIDADE . ' seconds')]);
  return nib_pix_buscar($db, $txid);
}
function nib_pix_buscar(PDO $db, string $txid): ?array { $q = $db->prepare('SELECT * FROM nib_pix WHERE txid = ?'); $q->execute([$txid]); return $q->fetch() ?: null; }

// Marca como paga (só uma vez). Com $avisar, manda notificação para o celular de quem tem conta.
function nib_pix_marcar_paga(PDO $db, array $c, string $e2e, string $quando, bool $avisar): bool {
  $q = $db->prepare("UPDATE nib_pix SET status = 'paga', pago_em = ?, e2eid = ? WHERE id = ? AND status <> 'paga'");
  $q->execute([$quando, mb_substr($e2e, 0, 40), $c['id']]);
  if ($q->rowCount() < 1) return false;
  if ($avisar && $c['pessoa_id']) {
    try {
      require_once __DIR__ . '/push-lib.php';
      $o = ['Dízimo' => 'seu dízimo', 'Oferta' => 'sua oferta', 'Campanha' => 'sua doação para a obra do templo'][$c['tipo']] ?? 'sua contribuição';
      nib_push_enviar([(int)$c['pessoa_id']], ['title' => 'Contribuição recebida', 'body' => 'Recebemos ' . $o . ' de R$ ' . number_format((float)$c['valor'], 2, ',', '.') . '. Obrigado pela sua generosidade!', 'url' => nib_base() . '#generosidade', 'tag' => 'nib-pix-' . $c['txid']]);
      $db->prepare('UPDATE nib_pix SET avisado = 1 WHERE id = ?')->execute([$c['id']]);
    } catch (Throwable $e) { error_log('pix aviso: ' . $e->getMessage()); }
  }
  return true;
}

// Atualiza o status de um Pix ainda em aberto, perguntando ao banco (no modo Sicoob).
function nib_pix_atualizar(PDO $db, array $c, bool $avisar = false): array {
  if ($c['status'] !== 'ativa') return $c;
  if ($c['modo'] === 'sicoob' && nib_pix_modo() === 'sicoob') {
    $ult = $c['consultado_em'] ? strtotime((string)$c['consultado_em']) : 0;
    if (time() - $ult >= NIB_PIX_CONSULTA_SEG) {
      $db->prepare('UPDATE nib_pix SET consultado_em = ? WHERE id = ?')->execute([nib_agora(), $c['id']]);
      try {
        [$st, $d] = nib_pix_sicoob($db, 'GET', '/cob/' . $c['txid']);
        if ($st === 200 && ($d['status'] ?? '') === 'CONCLUIDA') {
          $p = is_array($d['pix'][0] ?? null) ? $d['pix'][0] : [];
          $h = !empty($p['horario']) ? (new DateTimeImmutable((string)$p['horario']))->setTimezone(new DateTimeZone('America/Porto_Velho'))->format('Y-m-d H:i:s') : nib_agora();
          nib_pix_marcar_paga($db, $c, (string)($p['endToEndId'] ?? ''), $h, $avisar);
        } elseif ($st === 200 && str_starts_with((string)($d['status'] ?? ''), 'REMOVIDA')) {
          $db->prepare("UPDATE nib_pix SET status = 'expirada' WHERE id = ? AND status = 'ativa'")->execute([$c['id']]);
        }
      } catch (Throwable $e) { error_log('pix consulta: ' . $e->getMessage()); }
    }
  }
  // Passou da validade (com folga de 2 minutos para o banco confirmar): expira.
  $db->prepare("UPDATE nib_pix SET status = 'expirada' WHERE id = ? AND status = 'ativa' AND expira_em < ?")->execute([$c['id'], nib_em('-120 seconds')]);
  return nib_pix_buscar($db, (string)$c['txid']);
}

// O que o app recebe (sem dados de quem pagou).
function nib_pix_publico(array $c): array {
  $iso = fn($d) => $d ? (new DateTimeImmutable((string)$d, new DateTimeZone('America/Porto_Velho')))->format(DATE_ATOM) : null;
  return ['txid' => $c['txid'], 'tipo' => $c['tipo'], 'valor' => (float)$c['valor'], 'status' => $c['status'], 'codigo' => $c['status'] === 'ativa' ? $c['codigo'] : '',
    'expira_em' => $iso($c['expira_em']), 'pago_em' => $iso($c['pago_em']), 'simulado' => $c['modo'] === 'simulado'];
}
