<?php
// Pix das contribuições com confirmação automática: /app/api/pix.php?acao=...
// Pedido de Hilton (28/11/2026): o app mostra "Recebido" sozinho, sem o botão "Já fiz o Pix".
//   POST criar   {tipo, valor} -> Pix próprio desta contribuição (ou {automatico:false} se o modo estiver desligado)
//   GET  status&txid=...       -> situação (ativa, paga, expirada); no modo Sicoob pergunta ao banco
//   POST simular {txid}        -> só no modo simulado (teste): marca como paga
// Funciona com ou sem conta (visitante também contribui). Regras e configuração em pix-lib.php.
declare(strict_types=1);
define('NIB_APP_RUNTIME', true);
ini_set('display_errors', '0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
require __DIR__ . '/conta-lib.php';
require __DIR__ . '/pix-lib.php';

$acao = is_string($_GET['acao'] ?? null) ? $_GET['acao'] : '';
$post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

try {
  if ($post) nib_conferir_origem();
  $modo = nib_pix_modo();
  $d = $post ? nib_corpo() : [];

  switch ($post ? "post:$acao" : "get:$acao") {
    case 'post:criar': {
      if ($modo === 'desligado') nib_json(200, ['ok' => true, 'automatico' => false]);
      $db = nib_db();
      nib_limite('pix', nib_ip(), 30, 3600);
      $tipo = is_string($d['tipo'] ?? null) ? $d['tipo'] : '';
      if (!isset(NIB_PIX_TIPOS[$tipo])) nib_erro('Escolha dízimo, oferta ou obra do templo.');
      $valor = is_numeric($d['valor'] ?? null) ? round((float)$d['valor'], 2) : 0.0;
      if ($valor < 1 || $valor > 1000000) nib_erro('Informe um valor a partir de R$ 1,00.');
      $eu = nib_pessoa_logada();
      $c = nib_pix_criar($db, $eu ? (int)$eu['id'] : null, $tipo, $valor);
      nib_json(200, ['ok' => true, 'automatico' => true, 'pix' => nib_pix_publico($c)]);
    }

    case 'get:status': {
      $txid = $_GET['txid'] ?? '';
      if (!nib_pix_txid_ok($txid)) nib_erro('Pix não encontrado.', 404);
      $db = nib_db();
      $c = nib_pix_buscar($db, (string)$txid);
      if (!$c) nib_erro('Pix não encontrado.', 404);
      nib_json(200, ['ok' => true, 'pix' => nib_pix_publico(nib_pix_atualizar($db, $c))]);
    }

    case 'post:simular': {
      if ($modo !== 'simulado') nib_erro('Disponível só no ambiente de teste.', 403);
      $db = nib_db();
      $c = nib_pix_txid_ok($d['txid'] ?? null) ? nib_pix_buscar($db, (string)$d['txid']) : null;
      if (!$c || $c['modo'] !== 'simulado') nib_erro('Pix não encontrado.', 404);
      if ($c['status'] === 'ativa') nib_pix_marcar_paga($db, $c, 'E' . strtoupper(bin2hex(random_bytes(15))), nib_agora(), false);
      nib_json(200, ['ok' => true, 'pix' => nib_pix_publico(nib_pix_buscar($db, (string)$c['txid']))]);
    }

    default:
      nib_erro('Ação desconhecida.', 404);
  }
} catch (Throwable $e) {
  error_log('pix.php: ' . $e->getMessage());
  nib_erro('Não foi possível gerar o Pix agora. Tente de novo em instantes.', 503);
}
