<?php
// Formulaire « Réserver ma place » du site principal : enregistre le prospect et prévient Coach Olivier.
require dirname(__DIR__) . '/coach/lib.php';
header('Content-Type: application/json; charset=utf-8');
function fin(int $code, array $r): void { http_response_code($code); echo json_encode($r); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fin(405, ['ok' => false]);
if (trim((string)($_POST['site'] ?? '')) !== '') fin(200, ['ok' => true]); // piège à robots

$f = fn($k, $n = 120) => mb_substr(trim(preg_replace('/[\r\n\t]+/', ' ', (string)($_POST[$k] ?? ''))), 0, $n);
$name = $f('nom'); $offer = $f('offre', 60); $motiv = $f('motivation', 80);
$wa = preg_replace('/\D/', '', $f('whatsapp', 30));
if (mb_strlen($name) < 2 || strlen($wa) < 8 || strlen($wa) > 15) fin(400, ['ok' => false, 'err' => 'Vérifie ton nom et ton numéro WhatsApp.']);
if ($offer === '' || $motiv === '') fin(400, ['ok' => false, 'err' => 'Choisis une formule et ta raison.']);

$ipf = data_dir() . '/ip-p-' . md5($_SERVER['REMOTE_ADDR'] ?? '') . '.txt';
$hits = array_filter(explode(',', @file_get_contents($ipf) ?: ''), fn($x) => $x !== '' && $x > time() - 3600);
if (count($hits) >= 6) fin(429, ['ok' => false, 'err' => 'Trop d\'essais. Réessaie dans une heure.']);
$hits[] = time(); @file_put_contents($ipf, implode(',', $hits));

$pdo = db(); $now = date('c');
$ex = $pdo->prepare('SELECT * FROM prospects WHERE whatsapp=?'); $ex->execute([$wa]); $old = $ex->fetch();
if ($old) $pdo->prepare('UPDATE prospects SET updated_at=?, name=?, offer=?, motivation=? WHERE id=?')->execute([$now, $name, $offer, $motiv, $old['id']]);
else $pdo->prepare('INSERT INTO prospects(created_at,updated_at,name,whatsapp,offer,motivation) VALUES(?,?,?,?,?,?)')->execute([$now, $now, $name, $wa, $offer, $motiv]);

$admin = setting('admin_token');
$body = ($old ? "Prospect revenu (même numéro WhatsApp)\n\n" : "Nouveau prospect sur le site\n\n")
  . "Nom : $name\nWhatsApp : +$wa\nFormule : $offer\nPourquoi : $motiv\n\n"
  . "Lui écrire : https://wa.me/$wa\n"
  . ($admin ? "Onglet Prospects : https://smartenglishlearningcenter.com/coach/admin.php?t=$admin&tab=prospects\n" : '');
$hdr = "From: Site SELC <academy@smartenglishlearningcenter.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
@mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode('Nouveau prospect : ' . $name . ' (' . $offer . ')') . '?=', $body, $hdr);

fin(200, ['ok' => true]);
