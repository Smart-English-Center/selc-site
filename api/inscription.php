<?php
// Test de niveau + enregistrement oral + inscription : enregistre la candidature et prévient Coach Olivier.
require dirname(__DIR__) . '/coach/lib.php';
header('Content-Type: application/json; charset=utf-8');
function fin(int $code, array $r): void { http_response_code($code); echo json_encode($r); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fin(405, ['ok' => false]);

$f = fn($k, $n = 120) => mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', (string)($_POST[$k] ?? ''))), 0, $n);
$name = $f('nom'); $email = $f('email'); $country = $f('pays', 40); $city = $f('ville', 60); $offer = $f('offre', 60);
$wa = preg_replace('/\D/', '', $f('whatsapp', 30));
$consent = ($_POST['accord'] ?? '') === '1' ? 1 : 0;
$score = is_numeric($_POST['score'] ?? null) ? max(0, min(30, (int)$_POST['score'])) : null;
$suggested = $f('niveau', 40);
$secs = is_numeric($_POST['duree'] ?? null) ? max(0, min(200, (int)$_POST['duree'])) : null;

if ($name === '' || strlen($wa) < 8 || strlen($wa) > 15) fin(400, ['ok' => false, 'err' => 'Vérifie ton nom et ton numéro WhatsApp.']);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) fin(400, ['ok' => false, 'err' => 'Vérifie ton adresse e-mail.']);
if (!$consent) fin(400, ['ok' => false, 'err' => 'Coche la case d\'accord WhatsApp.']);

// Anti-abus : 6 envois par heure et par adresse IP.
$ipf = data_dir() . '/ip-' . md5($_SERVER['REMOTE_ADDR'] ?? '') . '.txt';
$hits = array_filter(explode(',', @file_get_contents($ipf) ?: ''), fn($x) => $x !== '' && $x > time() - 3600);
if (count($hits) >= 6) fin(429, ['ok' => false, 'err' => 'Trop d\'essais. Réessaie dans une heure.']);
$hits[] = time(); @file_put_contents($ipf, implode(',', $hits));

// Enregistrement oral (facultatif pour « Je ne parle pas du tout anglais »).
$audio = null;
if (!empty($_FILES['audio']) && $_FILES['audio']['error'] === UPLOAD_ERR_OK && $_FILES['audio']['size'] > 1000 && $_FILES['audio']['size'] < 15 * 1024 * 1024) {
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($_FILES['audio']['tmp_name']) ?: '';
  $ext = str_contains($mime, 'mp4') || str_contains($mime, 'm4a') || str_contains($mime, 'aac') ? 'm4a' : (str_contains($mime, 'ogg') ? 'ogg' : (str_contains($mime, 'mpeg') ? 'mp3' : (str_contains($mime, 'wav') ? 'wav' : 'webm')));
  if (!str_starts_with($mime, 'audio/') && !str_starts_with($mime, 'video/') && $mime !== 'application/octet-stream') fin(400, ['ok' => false, 'err' => 'Enregistrement non valable.']);
  $dir = data_dir() . '/enregistrements'; if (!is_dir($dir)) @mkdir($dir, 0750, true);
  $audio = date('Ymd-His') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
  if (!move_uploaded_file($_FILES['audio']['tmp_name'], $dir . '/' . $audio)) $audio = null;
}

$pdo = db(); $now = date('c');
$ex = $pdo->prepare('SELECT * FROM inscriptions WHERE whatsapp=?'); $ex->execute([$wa]); $old = $ex->fetch();
if ($old) {
  $pdo->prepare('UPDATE inscriptions SET updated_at=?, name=?, email=?, country=?, city=?, offer=?, consent_wa=1, score=?, suggested_level=?, audio_file=COALESCE(?, audio_file), audio_seconds=COALESCE(?, audio_seconds) WHERE id=?')
    ->execute([$now, $name, $email, $country, $city, $offer, $score, $suggested, $audio, $audio ? $secs : null, $old['id']]);
  $id = (int)$old['id'];
} else {
  $pdo->prepare('INSERT INTO inscriptions(created_at,updated_at,name,whatsapp,email,country,city,offer,consent_wa,score,suggested_level,audio_file,audio_seconds) VALUES(?,?,?,?,?,?,?,?,1,?,?,?,?)')
    ->execute([$now, $now, $name, $wa, $email, $country, $city, $offer, $score, $suggested, $audio, $audio ? $secs : null]);
  $id = (int)$pdo->lastInsertId();
}

$admin = setting('admin_token');
$body = ($old ? "Inscription MISE À JOUR (même numéro WhatsApp)\n\n" : "Nouvelle inscription sur le site\n\n")
  . "Nom : $name\nWhatsApp : +$wa\nE-mail : $email\nPays / ville : $country / $city\nFormule : $offer\n"
  . 'Questionnaire : ' . ($score === null ? 'non fait' : "$score/30") . " · niveau suggéré : $suggested\n"
  . 'Enregistrement oral : ' . ($audio ? ($secs ? "$secs s" : 'oui') : 'aucun') . "\n\n"
  . ($admin ? "Écouter et fixer le niveau : https://smartenglishlearningcenter.com/coach/admin.php?t=$admin&tab=inscriptions\n" : '');
$hdr = "From: Site SELC <academy@smartenglishlearningcenter.com>\r\n" . ($email ? "Reply-To: $email\r\n" : '') . "Content-Type: text/plain; charset=UTF-8\r\n";
@mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode('Nouvelle inscription : ' . $name . ' (' . $suggested . ')') . '?=', $body, $hdr);

fin(200, ['ok' => true, 'deja' => (bool)$old]);
