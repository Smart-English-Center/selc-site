<?php
// Réinscription des anciens apprenants (sans test) : arrive dans l'onglet Inscriptions de l'admin, Coach Olivier valide.
require dirname(__DIR__) . '/coach/lib.php';
header('Content-Type: application/json; charset=utf-8');
function fin(int $code, array $r): void { http_response_code($code); echo json_encode($r); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fin(405, ['ok' => false]);
if (trim((string)($_POST['site'] ?? '')) !== '') fin(200, ['ok' => true]); // piège à robots

$f = fn($k, $n = 120) => mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', (string)($_POST[$k] ?? ''))), 0, $n);
$name = $f('nom'); $email = strtolower($f('email')); $niv = $f('niveau', 5); $cr = $f('creneau', 80); $coach = $f('coach', 80); $message = $f('message', 500);
$wa = preg_replace('/\D/', '', $f('whatsapp', 30));
if (mb_strlen($name) < 2 || strlen($wa) < 8 || strlen($wa) > 15) fin(400, ['ok' => false, 'err' => 'Vérifie ton nom et ton numéro WhatsApp.']);
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fin(400, ['ok' => false, 'err' => 'Vérifie ton e-mail.']);
if (!in_array($niv, ['A1', 'A2', 'B1', 'B2', 'C1', '?'], true) || $cr === '') fin(400, ['ok' => false, 'err' => 'Choisis ton niveau et ton groupe.']);

$ipf = data_dir() . '/ip-r-' . md5($_SERVER['REMOTE_ADDR'] ?? '') . '.txt';
$hits = array_filter(explode(',', @file_get_contents($ipf) ?: ''), fn($x) => $x !== '' && $x > time() - 3600);
if (count($hits) >= 8) fin(429, ['ok' => false, 'err' => 'Trop d\'essais. Réessaie dans une heure.']);
$hits[] = time(); @file_put_contents($ipf, implode(',', $hits));

$pdo = db(); $now = date('c');
$offer = 'Réinscription · ' . $cr;
$note = trim(($coach ? 'Coach actuel : ' . $coach . '. ' : '') . ($message ? 'Message : ' . $message : ''));
$lvl = $niv === '?' ? null : $niv;
$ex = $pdo->prepare('SELECT * FROM inscriptions WHERE whatsapp=?'); $ex->execute([$wa]); $old = $ex->fetch();
if ($old) {
  $pdo->prepare("UPDATE inscriptions SET updated_at=?, name=?, email=?, offer=?, consent_wa=1, suggested_level=?, note=?, status=CASE WHEN status='archivé' THEN 'nouveau' ELSE status END WHERE id=?")
    ->execute([$now, $name, $email, $offer, $lvl, $note ?: $old['note'], $old['id']]);
} else {
  $pdo->prepare("INSERT INTO inscriptions(created_at,updated_at,name,whatsapp,email,offer,consent_wa,suggested_level,note) VALUES(?,?,?,?,?,?,1,?,?)")
    ->execute([$now, $now, $name, $wa, $email, $offer, $lvl, $note]);
}

$admin = setting('admin_token');
$body = "Réinscription d'un ancien apprenant\n\nNom : $name\nWhatsApp : +$wa\nE-mail : $email\nNiveau à commencer : $niv\nGroupe / jours : $cr\n"
  . ($coach ? "Coach actuel : $coach\n" : '') . ($message ? "Message : $message\n" : '')
  . ($admin ? "\nValider : https://smartenglishlearningcenter.com/coach/admin.php?t=$admin&tab=inscriptions\n" : '');
$hdr = "From: Site SELC <academy@smartenglishlearningcenter.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
@mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode('Réinscription : ' . $name . ' (' . $niv . ')') . '?=', $body, $hdr);
fin(200, ['ok' => true]);
