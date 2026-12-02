<?php
// Enregistre chaque test de niveau et prévient Coach Olivier par e-mail.
header('Content-Type: application/json; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); echo '{"ok":false}'; exit; }

$raw = file_get_contents('php://input', false, null, 0, 5000);
$d = json_decode($raw, true);
if (!is_array($d)) { http_response_code(400); echo '{"ok":false}'; exit; }

function champ($d, $k, $max = 120) {
  $v = isset($d[$k]) ? trim((string)$d[$k]) : '';
  $v = preg_replace('/[\r\n\t]+/', ' ', $v);
  return mb_substr($v, 0, $max);
}
$t = [
  'date'     => gmdate('Y-m-d H:i') . ' GMT',
  'nom'      => champ($d, 'nom'),
  'whatsapp' => champ($d, 'whatsapp', 40),
  'email'    => champ($d, 'email'),
  'pays'     => champ($d, 'pays', 40),
  'offre'    => champ($d, 'offre', 60),
  'niveau'   => champ($d, 'niveau', 40),
  'score'    => (isset($d['score']) && is_numeric($d['score'])) ? intval($d['score']) . '/30' : 'sans test',
];
if ($t['nom'] === '' || $t['whatsapp'] === '') { http_response_code(400); echo '{"ok":false}'; exit; }

// Anti-abus simple : 10 envois max par heure et par adresse IP.
$dir = dirname(__DIR__, 2) . '/selc-tests';
if (!is_dir($dir)) @mkdir($dir, 0750, true);
if (!is_dir($dir) || !is_writable($dir)) { $dir = __DIR__ . '/donnees'; if (!is_dir($dir)) @mkdir($dir, 0750, true); }
$ipf = $dir . '/ip-' . md5($_SERVER['REMOTE_ADDR'] ?? '') . '.txt';
$hits = array_filter(explode(',', @file_get_contents($ipf) ?: ''), function ($x) { return $x !== '' && $x > time() - 3600; });
if (count($hits) >= 10) { http_response_code(429); echo '{"ok":false}'; exit; }
$hits[] = time(); @file_put_contents($ipf, implode(',', $hits));

// Sauvegarde dans un fichier tableur (CSV).
$csv = $dir . '/tests-de-niveau.csv';
$nouveau = !file_exists($csv);
$f = @fopen($csv, 'a');
if ($f) {
  if ($nouveau) { fwrite($f, "\xEF\xBB\xBF"); fputcsv($f, array_keys($t), ';'); }
  fputcsv($f, array_map(function ($v) { return preg_match('/^([=@]|[+\-](?!\d))/', $v) ? "'" . $v : $v; }, array_values($t)), ';');
  fclose($f);
}

// Notification e-mail.
$to = 'academy@smartenglishlearningcenter.com';
$sujet = 'Nouveau test de niveau : ' . $t['nom'] . ' (' . $t['niveau'] . ')';
$corps = "Nouveau test de niveau sur le site\n\n"
  . "Date : {$t['date']}\nNom : {$t['nom']}\nWhatsApp : {$t['whatsapp']}\nE-mail : {$t['email']}\n"
  . "Pays : {$t['pays']}\nOffre choisie : {$t['offre']}\nNiveau estimé : {$t['niveau']}\nScore : {$t['score']}\n";
$entetes = "From: Site SELC <academy@smartenglishlearningcenter.com>\r\n"
  . (filter_var($t['email'], FILTER_VALIDATE_EMAIL) ? "Reply-To: {$t['email']}\r\n" : '')
  . "Content-Type: text/plain; charset=UTF-8\r\n";
$envoye = @mail($to, '=?UTF-8?B?' . base64_encode($sujet) . '?=', $corps, $entetes);

echo json_encode(['ok' => true, 'mail' => (bool)$envoye]);
