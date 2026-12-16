<?php
// Tests de fin de niveau : lecture du test (sans les réponses), envoi des réponses, résultat publié.
require dirname(__DIR__) . '/coach/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');
function out(int $code, array $r): void { http_response_code($code); echo json_encode($r); exit; }

$t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $t)) out(403, ['ok' => false, 'err' => 'Lien non valable.']);
$pdo = db();
$q = $pdo->prepare('SELECT * FROM test_invites WHERE token=?'); $q->execute([$t]); $inv = $q->fetch();
if (!$inv) out(403, ['ok' => false, 'err' => 'Lien non valable.']);
$def = test_def($inv['level']);
if (!$def) out(500, ['ok' => false, 'err' => 'Test introuvable.']);
$first = explode(' ', trim($inv['name']))[0];

// ---------- Résultat publié ----------
if (isset($_GET['r'])) {
  if (!$inv['published_at']) out(200, ['ok' => true, 'published' => false, 'name' => $first, 'level' => $def['level']]);
  $ws = json_decode((string)$inv['writing_scores'], true) ?: []; $ss = json_decode((string)$inv['speaking_scores'], true) ?: [];
  $ai = json_decode((string)$inv['ai_json'], true) ?: [];
  [, , $det] = test_scores($def, json_decode((string)$inv['answers'], true) ?: []);
  out(200, ['ok' => true, 'published' => true, 'name' => $first, 'level' => $def['level'], 'title' => $def['title'], 'subtitle' => $def['subtitle'],
    'pass' => $def['pass'], 'total' => (int)$inv['total'], 'verdict' => $inv['verdict'], 'comment' => $inv['comment'],
    'parts' => [
      ['Grammar', (int)$inv['grammar_score'], count($def['grammar'])],
      ['Vocabulary', (int)$inv['vocab_score'], count($def['vocabulary'])],
      ['Writing', array_sum(array_map('floatval', $ws)), 25],
      ['Speaking', array_sum(array_map('floatval', $ss)), 25],
    ],
    'writing_criteria' => array_map(fn($c, $i) => [$c[0], (float)($ws[$i] ?? 0), $c[1]], $def['writing']['criteria'], array_keys($def['writing']['criteria'])),
    'speaking_criteria' => array_map(fn($c, $i) => [$c[0], (float)($ss[$i] ?? 0), $c[1]], $def['speaking']['criteria'], array_keys($def['speaking']['criteria'])),
    'corrections' => $ai['corrections'] ?? [],
    'qcm' => $det, 'writing_text' => (string)$inv['writing'], 'writing_title' => $def['writing']['title'] ?? '',
    'speaking_comment' => (string)($inv['speaking_comment'] ?? ''),
  ]);
}

// ---------- Lecture du test ----------
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
  if ($inv['submitted_at']) out(200, ['ok' => true, 'state' => 'submitted', 'name' => $first, 'level' => $def['level'], 'published' => (bool)$inv['published_at']]);
  if (!$inv['started_at']) $pdo->prepare("UPDATE test_invites SET started_at=?, status='commencé' WHERE id=?")->execute([date('c'), $inv['id']]);
  $mk = fn($part) => array_map(fn($q, $i) => ['q' => $q[0], 'o' => seeded_shuffle($q[1], $t . $part . $i)], $def[$part], array_keys($def[$part]));
  out(200, ['ok' => true, 'state' => 'open', 'name' => $first, 'level' => $def['level'], 'title' => $def['title'], 'subtitle' => $def['subtitle'],
    'grammar' => $mk('grammar'), 'vocabulary' => $mk('vocabulary'),
    'writing' => array_diff_key($def['writing'], ['criteria' => 1]) + ['criteria' => $def['writing']['criteria']],
    'speaking' => $def['speaking']]);
}

// ---------- Envoi ----------
if ($inv['submitted_at']) out(409, ['ok' => false, 'err' => 'Ce test a déjà été envoyé.']);
$answers = json_decode((string)($_POST['answers'] ?? ''), true);
$writing = trim(mb_substr((string)($_POST['writing'] ?? ''), 0, 8000));
if (!is_array($answers) || count($answers['grammar'] ?? []) !== count($def['grammar']) || count($answers['vocabulary'] ?? []) !== count($def['vocabulary'])) out(400, ['ok' => false, 'err' => 'Réponds à toutes les questions de grammaire et de vocabulaire.']);
if (str_word_count($writing) < 10) out(400, ['ok' => false, 'err' => 'Ton texte (Writing) est trop court.']);
$nq = count($def['speaking']['questions']);
$dir = data_dir() . '/tests/' . (int)$inv['id']; if (!is_dir($dir)) @mkdir($dir, 0750, true);
$audio = [];
for ($i = 0; $i < $nq; $i++) {
  $f = $_FILES['audio' . $i] ?? null;
  if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] < 1000 || $f['size'] > 20 * 1024 * 1024) out(400, ['ok' => false, 'err' => 'Il manque l\'enregistrement de la question ' . ($i + 1) . ' du Speaking.']);
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) ?: '';
  $ext = str_contains($mime, 'mp4') || str_contains($mime, 'm4a') || str_contains($mime, 'aac') ? 'm4a' : (str_contains($mime, 'ogg') ? 'ogg' : (str_contains($mime, 'mpeg') ? 'mp3' : (str_contains($mime, 'wav') ? 'wav' : (str_contains($mime, 'amr') ? 'amr' : (str_contains($mime, '3gp') ? '3gp' : 'webm')))));
  $name = 'q' . ($i + 1) . '.' . $ext;
  if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) out(500, ['ok' => false, 'err' => 'Enregistrement impossible. Réessaie.']);
  $audio[] = ['file' => $name, 'sec' => (int)($_POST['sec' . $i] ?? 0)];
}
[$g, $v] = test_scores($def, $answers);
$pdo->prepare("UPDATE test_invites SET submitted_at=?, status='rendu', answers=?, writing=?, audio=?, grammar_score=?, vocab_score=? WHERE id=?")
  ->execute([date('c'), json_encode($answers, JSON_UNESCAPED_UNICODE), $writing, json_encode($audio), $g, $v, $inv['id']]);
$admin = setting('admin_token');
@mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode('Test ' . $def['level'] . ' rendu : ' . $inv['name']) . '?=',
  $inv['name'] . " a envoyé son test de fin de niveau " . $def['level'] . ".\nGrammar : $g/" . count($def['grammar']) . " · Vocabulary : $v/" . count($def['vocabulary']) . "\n\nCorriger : https://smartenglishlearningcenter.com/coach/admin.php?t=$admin&tab=tests&id=" . $inv['id'] . "\n",
  "From: Site SELC <academy@smartenglishlearningcenter.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n");
out(200, ['ok' => true]);
