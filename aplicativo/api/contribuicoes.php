<?php
declare(strict_types=1);
define('NIB_APP_RUNTIME', true);
require __DIR__ . '/conta-lib.php';

function nib_contribuicao_publica(array $r): array {
  return [
    'day' => substr($r['criado_em'], 0, 10),
    'type' => ['dizimo' => 'Dízimo', 'oferta' => 'Oferta', 'campanha' => 'Campanha'][$r['categoria']],
    'amount' => (int)$r['centavos'] / 100,
    'status' => $r['confirmado_em'] !== null ? 'ok' : ($r['informado_em'] !== null ? 'reported' : 'pending'),
    'app' => true,
    'txid' => $r['txid'],
    'comprovante' => (bool)($r['comprovante'] ?? false),
  ];
}

$acao = $_GET['acao'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
  if ($metodo === 'POST') nib_conferir_origem();
  $eu = nib_pessoa_logada();
  if (!$eu) nib_erro('Entre na sua conta para acessar suas contribuições.', 401);
  $db = nib_db();
  $pessoa = (int)$eu['id'];

  if ($metodo === 'GET' && $acao === 'lista') {
    $q = $db->prepare('SELECT c.txid, c.categoria, c.centavos, c.criado_em, c.informado_em, c.confirmado_em,
        EXISTS(SELECT 1 FROM nib_comprovantes_contribuicao a WHERE a.contribuicao_id = c.id) AS comprovante
      FROM nib_contribuicoes c WHERE c.pessoa_id = ? ORDER BY c.criado_em DESC, c.id DESC');
    $q->execute([$pessoa]);
    nib_json(200, ['ok' => true, 'lancamentos' => array_map('nib_contribuicao_publica', $q->fetchAll())]);
  }

  if ($metodo === 'POST' && $acao === 'gerar-pix') {
    $d = nib_corpo();
    $pedido = $d['pedido'] ?? '';
    $categoria = $d['categoria'] ?? '';
    $centavos = $d['centavos'] ?? null;
    $prefixos = ['dizimo' => 'DIZ', 'oferta' => 'OFE', 'campanha' => 'OBRA'];
    if (!is_string($pedido) || !preg_match('/\A[a-f0-9]{32}\z/', $pedido)) nib_erro('Pedido de Pix inválido.');
    if (!is_string($categoria) || !isset($prefixos[$categoria])) nib_erro('Escolha a finalidade da contribuição.');
    if (!is_int($centavos) || $centavos < 100 || $centavos > 100000000) nib_erro('Informe um valor entre R$ 1,00 e R$ 1.000.000,00.');

    $agora = nib_agora();
    $txid = $prefixos[$categoria] . str_replace('-', '', substr($agora, 0, 10)) . strtoupper(bin2hex(random_bytes(6)));
    $q = $db->prepare('INSERT INTO nib_contribuicoes (pessoa_id, pedido, txid, categoria, centavos, criado_em)
      VALUES (?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id');
    $q->execute([$pessoa, $pedido, $txid, $categoria, $centavos, $agora]);
    $q = $db->prepare('SELECT txid, categoria, centavos, criado_em, informado_em, confirmado_em FROM nib_contribuicoes WHERE pessoa_id = ? AND pedido = ?');
    $q->execute([$pessoa, $pedido]);
    $r = $q->fetch();
    if (!$r) throw new RuntimeException('Registro Pix não encontrado após gravação.');
    if ($r['categoria'] !== $categoria || (int)$r['centavos'] !== $centavos) {
      nib_erro('Este pedido de Pix já foi usado com outros dados.', 409);
    }
    nib_json(200, ['ok' => true, 'lancamento' => nib_contribuicao_publica($r)]);
  }

  if ($metodo === 'POST' && $acao === 'informar-pagamento') {
    $txid = nib_corpo()['txid'] ?? '';
    if (!is_string($txid) || !preg_match('/\A[A-Z0-9]{1,25}\z/', $txid)) nib_erro('Referência Pix inválida.');
    $q = $db->prepare('UPDATE nib_contribuicoes SET informado_em = COALESCE(informado_em, ?) WHERE pessoa_id = ? AND txid = ?');
    $q->execute([nib_agora(), $pessoa, $txid]);
    $q = $db->prepare('SELECT c.txid, c.categoria, c.centavos, c.criado_em, c.informado_em, c.confirmado_em,
        EXISTS(SELECT 1 FROM nib_comprovantes_contribuicao a WHERE a.contribuicao_id = c.id) AS comprovante
      FROM nib_contribuicoes c WHERE c.pessoa_id = ? AND c.txid = ?');
    $q->execute([$pessoa, $txid]);
    $r = $q->fetch();
    if (!$r) nib_erro('Lançamento não encontrado.', 404);
    nib_json(200, ['ok' => true, 'lancamento' => nib_contribuicao_publica($r)]);
  }

  if ($metodo === 'POST' && in_array($acao, ['tesouraria-buscar', 'tesouraria-historico', 'tesouraria-declaracao'], true)) {
    if (!nib_tem_papel($eu, ['tesouraria'])) nib_erro('Área exclusiva da tesouraria.', 403);
    $d = nib_corpo();
    if ($acao === 'tesouraria-buscar') {
      $nome = nib_texto($d['nome'] ?? '', 120);
      if ($nome === '') nib_erro('Informe o nome do contribuinte.');
      $busca = strtr($nome, ['!' => '!!', '%' => '!%', '_' => '!_']);
      $q = $db->prepare("SELECT p.id, p.nome FROM nib_pessoas p WHERE p.nome LIKE ? ESCAPE '!'
        AND EXISTS (SELECT 1 FROM nib_contribuicoes c WHERE c.pessoa_id = p.id) ORDER BY p.nome, p.id LIMIT 30");
      $q->execute(['%' . $busca . '%']);
      nib_json(200, ['ok' => true, 'pessoas' => $q->fetchAll()]);
    }

    $id = $d['id'] ?? null;
    $ano = $d['ano'] ?? '';
    if (!is_int($id) || $id < 1 || !is_string($ano) || !preg_match('/\A[1-9][0-9]{3}\z/', $ano) || $ano === '9999') {
      nib_erro('Informe o contribuinte e o ano.');
    }
    $q = $db->prepare('SELECT p.id, p.nome FROM nib_pessoas p WHERE p.id = ?
      AND EXISTS (SELECT 1 FROM nib_contribuicoes c WHERE c.pessoa_id = p.id)');
    $q->execute([$id]);
    $contribuinte = $q->fetch();
    if (!$contribuinte) nib_erro('Contribuinte não encontrado.', 404);
    $declaracao = $acao === 'tesouraria-declaracao';
    $q = $db->prepare('SELECT c.txid, c.categoria, c.centavos, c.criado_em, c.informado_em, c.confirmado_em
      FROM nib_contribuicoes c WHERE c.pessoa_id = ? AND c.criado_em >= ? AND c.criado_em < ?'
      . ($declaracao ? ' AND c.confirmado_em IS NOT NULL' : '') . ' ORDER BY c.criado_em DESC, c.id DESC');
    $q->execute([$id, $ano . '-01-01', ((int)$ano + 1) . '-01-01']);
    $lancamentos = $q->fetchAll();
    if ($declaracao && !$lancamentos) nib_erro('Este contribuinte não tem lançamentos confirmados no ano selecionado.', 409);
    nib_registrar($pessoa, $declaracao ? 'contribuicao-declaracao' : 'contribuicao-historico', $id, $ano);
    nib_json(200, ['ok' => true, 'pessoa' => $contribuinte, 'ano' => $ano,
      'lancamentos' => array_map('nib_contribuicao_publica', $lancamentos)]);
  }

  nib_erro('Ação desconhecida.', 404);
} catch (Throwable $e) {
  error_log('contribuicoes.php: ' . $e->getMessage());
  nib_erro('Serviço indisponível no momento. Tente de novo em instantes.', 503);
}
