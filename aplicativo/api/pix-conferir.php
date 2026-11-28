<?php
// Confere no banco os Pix das contribuições que ainda estão em aberto (quem fechou o app antes de ver "Recebido").
// Quando acha um pago, marca no app e manda a notificação "Contribuição recebida" para quem tem conta.
//
// Uso (Cron do cPanel, a cada 5 minutos):
//   php /home/novaigre/public_html/app/api/pix-conferir.php
// Só roda pela linha de comando. Pelo navegador responde 404. Sem o modo Sicoob ligado, só expira os vencidos.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('NIB_APP_RUNTIME', true);
if (empty($_SERVER['DOCUMENT_ROOT'])) $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 2); // public_html
require __DIR__ . '/conta-lib.php';
require __DIR__ . '/pix-lib.php';

$db = nib_db();
// Em aberto e criados nas últimas 2 horas (depois disso o banco já não aceita o pagamento).
$q = $db->prepare("SELECT * FROM nib_pix WHERE status = 'ativa' AND criado_em > ? ORDER BY id LIMIT 300");
$q->execute([nib_em('-2 hours')]);
$pagos = 0; $abertos = 0;
foreach ($q->fetchAll() as $c) {
  $novo = nib_pix_atualizar($db, $c, true);
  if ($novo && $novo['status'] === 'paga') $pagos++; elseif ($novo && $novo['status'] === 'ativa') $abertos++;
}
// Os mais antigos que ficaram para trás só expiram.
$x = $db->prepare("UPDATE nib_pix SET status = 'expirada' WHERE status = 'ativa' AND expira_em < ?"); $x->execute([nib_em('-120 seconds')]);
echo date('Y-m-d H:i') . " modo=" . nib_pix_modo() . " pagos=$pagos abertos=$abertos expirados=" . $x->rowCount() . "\n";
