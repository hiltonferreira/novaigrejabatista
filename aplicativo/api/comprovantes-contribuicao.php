<?php
declare(strict_types=1);
define('NIB_APP_RUNTIME', true);
require __DIR__ . '/conta-lib.php';

function nib_comprovante_txid($valor): string {
  if (!is_string($valor) || !preg_match('/\A[A-Z0-9]{1,25}\z/', $valor)) nib_erro('Referência Pix inválida.');
  return $valor;
}

function nib_comprovante_arquivo(array $f): array {
  $erro = $f['error'] ?? UPLOAD_ERR_NO_FILE;
  $temp = $f['tmp_name'] ?? '';
  if ($erro === UPLOAD_ERR_INI_SIZE || $erro === UPLOAD_ERR_FORM_SIZE || ($f['size'] ?? 0) > 5 * 1024 * 1024) {
    nib_erro('Envie um comprovante de até 5 MB.', 413);
  }
  if ($erro !== UPLOAD_ERR_OK || !is_string($temp) || !is_uploaded_file($temp)) nib_erro('Selecione o comprovante e tente novamente.');
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temp);
  if (!in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'], true)) {
    nib_erro('Envie um PDF, JPEG, PNG ou WebP.', 415);
  }
  $dados = file_get_contents($temp);
  if (!$dados) nib_erro('Não foi possível ler o comprovante.');
  if ($mime === 'application/pdf') return [$mime, $dados];

  $dim = @getimagesizefromstring($dados);
  if (!$dim || $dim[0] < 1 || $dim[1] < 1 || $dim[0] * $dim[1] > 20000000) {
    nib_erro('Envie uma imagem legível de até 20 megapixels.');
  }
  $origem = @imagecreatefromstring($dados);
  if (!$origem) nib_erro('Não foi possível ler a imagem.');
  $maior = max($dim[0], $dim[1]);
  if ($maior > 2400) {
    $escala = 2400 / $maior;
    $reduzida = imagescale($origem, max(1, (int)round($dim[0] * $escala)), max(1, (int)round($dim[1] * $escala)), IMG_BICUBIC);
    if (!$reduzida) throw new RuntimeException('Não foi possível reduzir o comprovante.');
    $origem = $reduzida;
  }
  ob_start();
  $gravou = imagewebp($origem, null, 88);
  $webp = (string)ob_get_clean();
  if (!$gravou || !str_starts_with($webp, 'RIFF') || strlen($webp) > 5 * 1024 * 1024) {
    throw new RuntimeException('Não foi possível preparar o WebP.');
  }
  return ['image/webp', $webp];
}

$acao = $_GET['acao'] ?? '';
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$db = null;
try {
  if ($metodo === 'POST') nib_conferir_origem();
  $eu = nib_pessoa_logada();
  if (!$eu) nib_erro('Entre para acessar os comprovantes.', 401);
  $db = nib_db();
  $pessoa = (int)$eu['id'];
  $tesouraria = nib_tem_papel($eu, ['tesouraria']);

  if ($metodo === 'GET' && $acao === 'fila') {
    if (!$tesouraria) nib_erro('Área exclusiva da tesouraria.', 403);
    $q = $db->prepare('SELECT p.nome, c.txid, c.criado_em, c.categoria, c.centavos, a.versao
      FROM nib_comprovantes_contribuicao a JOIN nib_contribuicoes c ON c.id = a.contribuicao_id
      JOIN nib_pessoas p ON p.id = c.pessoa_id
      WHERE c.confirmado_em IS NULL AND c.pessoa_id <> ? ORDER BY a.enviado_em, c.id');
    $q->execute([$pessoa]);
    $tipos = ['dizimo' => 'Dízimo', 'oferta' => 'Oferta', 'campanha' => 'Obra do templo'];
    $fila = array_map(static fn($r) => [
      'nome' => $r['nome'], 'txid' => $r['txid'], 'day' => substr($r['criado_em'], 0, 10),
      'categoria' => $tipos[$r['categoria']], 'amount' => (int)$r['centavos'] / 100, 'versao' => $r['versao'],
    ], $q->fetchAll());
    nib_json(200, ['ok' => true, 'fila' => $fila]);
  }

  if ($metodo === 'GET' && $acao === 'arquivo') {
    $txid = nib_comprovante_txid($_GET['txid'] ?? null);
    $q = $db->prepare('SELECT c.pessoa_id, a.mime, a.arquivo, a.versao FROM nib_comprovantes_contribuicao a
      JOIN nib_contribuicoes c ON c.id = a.contribuicao_id WHERE c.txid = ? AND c.pessoa_id IS NOT NULL');
    $q->execute([$txid]);
    $r = $q->fetch();
    if (!$r || ((int)$r['pessoa_id'] !== $pessoa && !$tesouraria)) nib_erro('Comprovante não encontrado.', 404);
    if (isset($_GET['versao']) && $_GET['versao'] !== $r['versao']) nib_erro('O arquivo foi substituído. Atualize a lista.', 409);
    $ext = $r['mime'] === 'image/webp' ? 'webp' : 'pdf';
    header('Content-Type: ' . $r['mime']);
    header('Content-Disposition: attachment; filename="comprovante-' . $txid . '.' . $ext . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $r['arquivo'];
    exit;
  }

  if ($metodo === 'POST' && $acao === 'enviar') {
    if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
      nib_erro('Envie um comprovante de até 5 MB.', 413);
    }
    $txid = nib_comprovante_txid($_POST['txid'] ?? null);
    $q = $db->prepare('SELECT id, confirmado_em FROM nib_contribuicoes WHERE txid = ? AND pessoa_id = ? FOR UPDATE');
    $db->beginTransaction();
    $q->execute([$txid, $pessoa]);
    $r = $q->fetch();
    if (!$r || $r['confirmado_em'] !== null) {
      $db->rollBack();
      if (!$r) nib_erro('Lançamento não encontrado.', 404);
      nib_erro('O lançamento já foi confirmado.', 409);
    }
    [$mime, $arquivo] = nib_comprovante_arquivo($_FILES['comprovante'] ?? []);
    $q = $db->prepare('INSERT INTO nib_comprovantes_contribuicao (contribuicao_id, mime, arquivo, versao, enviado_em)
      VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE mime = VALUES(mime), arquivo = VALUES(arquivo), versao = VALUES(versao), enviado_em = VALUES(enviado_em)');
    $agora = nib_agora();
    $q->execute([$r['id'], $mime, $arquivo, hash('sha256', $arquivo), $agora]);
    $db->prepare('UPDATE nib_contribuicoes SET informado_em = COALESCE(informado_em, ?) WHERE id = ?')->execute([$agora, $r['id']]);
    $db->commit();
    nib_json(200, ['ok' => true]);
  }

  if ($metodo === 'POST' && $acao === 'confirmar') {
    if (!$tesouraria) nib_erro('Área exclusiva da tesouraria.', 403);
    $d = nib_corpo();
    $txid = nib_comprovante_txid($d['txid'] ?? null);
    $versao = $d['versao'] ?? '';
    if (!is_string($versao) || !preg_match('/\A[a-f0-9]{64}\z/', $versao)) nib_erro('Selecione um comprovante válido.');
    $db->beginTransaction();
    $q = $db->prepare('SELECT id, pessoa_id, confirmado_em FROM nib_contribuicoes WHERE txid = ? FOR UPDATE');
    $q->execute([$txid]);
    $r = $q->fetch();
    if (!$r || $r['pessoa_id'] === null || (int)$r['pessoa_id'] === $pessoa) {
      $db->rollBack();
      nib_erro('Lançamento indisponível para conferência.', 404);
    }
    $q = $db->prepare('SELECT versao FROM nib_comprovantes_contribuicao WHERE contribuicao_id = ? FOR UPDATE');
    $q->execute([$r['id']]);
    if ($q->fetchColumn() !== $versao) {
      $db->rollBack();
      nib_erro('O comprovante mudou. Atualize a lista para conferir o arquivo novo.', 409);
    }
    if ($r['confirmado_em'] === null) {
      $db->prepare('UPDATE nib_contribuicoes SET confirmado_em = ? WHERE id = ?')->execute([nib_agora(), $r['id']]);
      nib_registrar($pessoa, 'contribuicao-confirmada', (int)$r['id']);
    }
    $db->commit();
    nib_json(200, ['ok' => true]);
  }

  nib_erro('Ação desconhecida.', 404);
} catch (Throwable $e) {
  if ($db && $db->inTransaction()) $db->rollBack();
  error_log('comprovantes-contribuicao.php: ' . $e->getMessage());
  nib_erro('Não foi possível concluir a operação. Tente novamente em instantes.', 503);
}
