<?php
// Page d'administration de Coach Olivier (lien privé ?t=...).
require __DIR__ . '/lib.php';
@set_time_limit(150);
$t = require_admin();
$pdo = db();
if (isset($_GET['audio']) || isset($_GET['taudio'])) {
  if (isset($_GET['taudio'])) {
    $q = $pdo->prepare('SELECT audio FROM test_invites WHERE id=?'); $q->execute([(int)$_GET['taudio']]);
    $list = json_decode((string)$q->fetchColumn(), true) ?: []; $n = (int)($_GET['q'] ?? 0);
    $path = isset($list[$n]['file']) ? data_dir() . '/tests/' . (int)$_GET['taudio'] . '/' . basename($list[$n]['file']) : '';
  } else {
    $q = $pdo->prepare('SELECT audio_file FROM inscriptions WHERE id=?'); $q->execute([(int)$_GET['audio']]);
    $file = $q->fetchColumn(); $path = $file ? data_dir() . '/enregistrements/' . basename($file) : '';
  }
  if (!$path || !is_file($path)) { http_response_code(404); exit; }
  $types = ['m4a' => 'audio/mp4', 'ogg' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'webm' => 'audio/webm'];
  $size = filesize($path); $start = 0; $end = $size - 1;
  header('Content-Type: ' . ($types[pathinfo($path, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
  header('Accept-Ranges: bytes'); header('Cache-Control: private, max-age=3600'); header('X-Robots-Tag: noindex');
  if (preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'] ?? '', $m)) {
    if ($m[1] !== '') { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); } elseif ($m[2] !== '') { $start = max(0, $size - (int)$m[2]); }
    if ($start > $end) { http_response_code(416); header("Content-Range: bytes */$size"); exit; }
    http_response_code(206); header("Content-Range: bytes $start-$end/$size");
  }
  header('Content-Length: ' . ($end - $start + 1));
  $fh = fopen($path, 'rb'); fseek($fh, $start); $left = $end - $start + 1;
  while ($left > 0 && !feof($fh)) { $chunk = fread($fh, min(65536, $left)); echo $chunk; $left -= strlen($chunk); }
  exit;
}
$tab = (string)($_GET['tab'] ?? 'bord');
$msg = '';
$u = fn(array $q = []) => '?' . http_build_query(array_merge(['t' => $t], $q));

// ---------- Actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $a = (string)($_POST['a'] ?? '');
  $s = fn($k, $n = 120) => mb_substr(trim((string)($_POST[$k] ?? '')), 0, $n);
  if ($a === 'coach_add' && $s('name') !== '') {
    $pdo->prepare('INSERT INTO coaches(name,email,whatsapp,token) VALUES(?,?,?,?)')->execute([$s('name'), $s('email'), wa_num($s('whatsapp', 30)) ?: null, new_token()]);
    $msg = 'Coach ajouté.'; $tab = 'coachs';
  } elseif ($a === 'coach_save' && $s('name') !== '') {
    $cs = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['contract_start'] ?? '')) ? $_POST['contract_start'] : null;
    $pdo->prepare('UPDATE coaches SET name=?, email=?, whatsapp=?, rate=?, contract_start=? WHERE id=?')->execute([$s('name'), $s('email'), wa_num($s('whatsapp', 30)) ?: null, (int)($_POST['rate'] ?? 0) === 60000 ? 60000 : 75000, $cs, (int)$_POST['id']]);
    $msg = 'Coach mis à jour.'; $tab = 'coachs';
  } elseif ($a === 'rccm') {
    set_setting('rccm', $s('rccm', 60)); $msg = 'Numéro RCCM enregistré.'; $tab = 'coachs';
  } elseif ($a === 'contrat_reset') {
    $pdo->prepare('UPDATE coaches SET signed_at=NULL, signed_name=NULL, signed_ip=NULL WHERE id=?')->execute([(int)$_POST['id']]); $msg = 'Signature annulée : le coach peut signer à nouveau.'; $tab = 'coachs';
  } elseif ($a === 'coach_token') {
    $pdo->prepare('UPDATE coaches SET token=? WHERE id=?')->execute([new_token(), (int)$_POST['id']]);
    $msg = 'Nouveau lien créé : l\'ancien ne marche plus.'; $tab = 'coachs';
  } elseif ($a === 'coach_toggle') {
    $pdo->prepare('UPDATE coaches SET active=1-active WHERE id=?')->execute([(int)$_POST['id']]); $tab = 'coachs';
  } elseif ($a === 'group_save' && $s('name') !== '') {
    $days = implode(',', array_filter(array_map('intval', (array)($_POST['days'] ?? [])), fn($x) => $x >= 1 && $x <= 7));
    $vals = [$s('name'), (int)$_POST['coach_id'] ?: null, $days, $s('start_time', 5) ?: '20:30', $s('end_time', 5) ?: '22:00', $s('starts_on', 10) ?: null, empty($_POST['active']) ? 0 : 1, empty($_POST['individual']) ? 0 : 1];
    if ((int)($_POST['id'] ?? 0)) { $vals[] = (int)$_POST['id']; $pdo->prepare('UPDATE groups SET name=?,coach_id=?,days=?,start_time=?,end_time=?,starts_on=?,active=?,individual=? WHERE id=?')->execute($vals); }
    else $pdo->prepare('INSERT INTO groups(name,coach_id,days,start_time,end_time,starts_on,active,individual) VALUES(?,?,?,?,?,?,?,?)')->execute($vals);
    $msg = 'Groupe enregistré.'; $tab = 'groupes';
  } elseif ($a === 'ancien_add') {
    $name = $s('name'); $email = strtolower($s('email')); $lvl = in_array($_POST['level'] ?? '', ['A1', 'A2', 'B1', 'B2', 'C1'], true) ? $_POST['level'] : '';
    $ind = in_array($_POST['ind'] ?? '', ['225', '221', '223', '226', '224'], true) ? $_POST['ind'] : '225';
    $num = preg_replace('/\D/', '', $s('whatsapp', 30));
    if (str_starts_with($num, $ind) && strlen($num) > 10) $num = substr($num, strlen($ind));
    if ($ind !== '225') $num = ltrim($num, '0');
    $wa = $ind . $num;
    $gid = (int)($_POST['group_id'] ?? 0) ?: null;
    $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['start'] ?? '')) ? $_POST['start'] : '';
    if (!$start && $gid) $start = (string)$pdo->query('SELECT starts_on FROM groups WHERE id=' . (int)$gid)->fetchColumn();
    if (mb_strlen($name) < 2 || strlen($wa) < 9 || !filter_var($email, FILTER_VALIDATE_EMAIL) || !$lvl || !$start) {
      $msg = '⚠️ Remplis le nom, le WhatsApp, l\'e-mail, le niveau et le groupe (ou la date de début).';
    } else {
      $now = date('c');
      $q = $pdo->prepare('SELECT * FROM inscriptions WHERE whatsapp=?'); $q->execute([$wa]); $ins = $q->fetch();
      if ($ins) { $pdo->prepare("UPDATE inscriptions SET name=?, email=?, status='validé', final_level=?, offer=COALESCE(offer,'Ancien apprenant'), updated_at=? WHERE id=?")->execute([$name, $email, $lvl, $now, $ins['id']]); $iid = (int)$ins['id']; $sid = (int)$ins['student_id']; }
      else { $pdo->prepare("INSERT INTO inscriptions(created_at,updated_at,name,whatsapp,email,offer,status,final_level,note) VALUES(?,?,?,?,?,'Ancien apprenant','validé',?,?)")->execute([$now, $now, $name, $wa, $email, $lvl, 'Ajouté directement (ancien apprenant)']); $iid = (int)$pdo->lastInsertId(); $sid = 0; }
      if (!$sid) { $q = $pdo->prepare('SELECT id FROM students WHERE inscription_id=? OR replace(replace(whatsapp,"+","")," ","")=? LIMIT 1'); $q->execute([$iid, $wa]); $sid = (int)$q->fetchColumn(); }
      if ($sid) $pdo->prepare('UPDATE students SET name=?, whatsapp=?, email=?, level=?, group_id=?, active=1, inscription_id=? WHERE id=?')->execute([$name, '+' . $wa, $email, $lvl, $gid, $iid, $sid]);
      else { $pdo->prepare('INSERT INTO students(name, whatsapp, email, level, group_id, inscription_id) VALUES(?,?,?,?,?,?)')->execute([$name, '+' . $wa, $email, $lvl, $gid, $iid]); $sid = (int)$pdo->lastInsertId(); }
      fee_save_from_post($pdo, $sid, $start);
      $pdo->prepare('UPDATE inscriptions SET student_id=? WHERE id=?')->execute([$sid, $iid]);
      $r = devoirs_call(['a' => 'enroll', 'name' => $name, 'email' => $email, 'whatsapp' => $wa, 'country' => '', 'level' => $lvl, 'start' => $start]);
      if (!empty($r['ok'])) {
        $pdo->prepare('UPDATE inscriptions SET devoirs_token=?, devoirs_start=?, devoirs_error=NULL WHERE id=?')->execute([$r['token'], $start, $iid]);
        $msg = '✅ ' . $name . ' est inscrit(e) en ' . $lvl . ($gid ? ' dans ' . $pdo->query('SELECT name FROM groups WHERE id=' . (int)$gid)->fetchColumn() : '') . ', exercices par WhatsApp dès le ' . date('d/m/Y', strtotime($start)) . '. Lien de ses exercices : https://smartenglishlearningcenter.com/exercices/?t=' . $r['token'];
      } else { $pdo->prepare('UPDATE inscriptions SET devoirs_error=? WHERE id=?')->execute([mb_substr((string)($r['err'] ?? 'erreur'), 0, 300), $iid]); $msg = '⚠️ ' . $name . ' est ajouté(e) au groupe, mais l\'inscription aux devoirs a échoué : ' . ($r['err'] ?? 'erreur') . '. Réessaie depuis sa fiche dans Inscriptions.'; }
    }
    $tab = 'inscriptions';
  } elseif ($a === 'insc_valider') {
    $ins = $pdo->prepare('SELECT * FROM inscriptions WHERE id=?'); $ins->execute([(int)$_POST['id']]); $ins = $ins->fetch();
    $lvl = in_array($_POST['final_level'] ?? '', ['A0', 'A1', 'A2', 'B1', 'B2', 'C1'], true) ? $_POST['final_level'] : '';
    if ($ins && $lvl) {
      $gid = (int)($_POST['group_id'] ?? 0) ?: null;
      if ($ins['student_id']) {
        $pdo->prepare('UPDATE students SET name=?, whatsapp=?, email=?, level=?, group_id=?, active=1 WHERE id=?')->execute([$ins['name'], '+' . $ins['whatsapp'], $ins['email'], $lvl, $gid, $ins['student_id']]);
        $sid = (int)$ins['student_id'];
      } else {
        $pdo->prepare('INSERT INTO students(name, whatsapp, email, level, group_id, inscription_id) VALUES(?,?,?,?,?,?)')->execute([$ins['name'], '+' . $ins['whatsapp'], $ins['email'], $lvl, $gid, $ins['id']]);
        $sid = (int)$pdo->lastInsertId();
      }
      $pdo->prepare("UPDATE inscriptions SET status='validé', final_level=?, student_id=?, note=?, updated_at=? WHERE id=?")->execute([$lvl, $sid, $s('note', 500), date('c'), $ins['id']]);
      $msg = $ins['name'] . ' validé(e) en ' . $lvl . ($gid ? ' et placé(e) dans ' . ($pdo->query('SELECT name FROM groups WHERE id=' . $gid)->fetchColumn() ?: 'le groupe') : ' (sans groupe pour l\'instant)') . '.';
      $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['start'] ?? '')) ? $_POST['start'] : '';
      if (!empty($_POST['activer']) && $start) {
        if (!$ins['email']) $msg .= ' ⚠️ Pas d\'e-mail : impossible d\'activer les exercices.';
        else {
          $r = devoirs_call(['a' => 'enroll', 'name' => $ins['name'], 'email' => $ins['email'], 'whatsapp' => $ins['whatsapp'], 'country' => (string)$ins['country'], 'level' => $lvl === 'A0' ? 'A1' : $lvl, 'start' => $start]);
          if (!empty($r['ok'])) { $pdo->prepare('UPDATE inscriptions SET devoirs_token=?, devoirs_start=?, devoirs_error=NULL WHERE id=?')->execute([$r['token'], $start, $ins['id']]); $msg .= ' 📲 Exercices WhatsApp activés dès le ' . date('d/m/Y', strtotime($start)) . '.'; }
          else { $pdo->prepare('UPDATE inscriptions SET devoirs_error=? WHERE id=?')->execute([mb_substr((string)($r['err'] ?? 'erreur'), 0, 300), $ins['id']]); $msg .= ' ⚠️ Activation des exercices impossible : ' . ($r['err'] ?? 'erreur'); }
        }
      }
      fee_save_from_post($pdo, $sid, $start ?: null);
    } else $msg = 'Choisis le niveau final.';
    $tab = 'inscriptions';
  } elseif ($a === 'devoirs_secret' && preg_match('/^[a-f0-9]{48}$/', (string)($_POST['secret'] ?? ''))) {
    set_setting('devoirs_secret', (string)$_POST['secret']); $msg = 'Clé de liaison des devoirs enregistrée.'; $tab = 'inscriptions';
  } elseif ($a === 'insc_devoirs') {
    $ins = $pdo->prepare('SELECT * FROM inscriptions WHERE id=?'); $ins->execute([(int)$_POST['id']]); $ins = $ins->fetch();
    $start = (string)($_POST['start'] ?? '');
    if ($ins && $ins['final_level'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) && $ins['email']) {
      $lvl = $ins['final_level'] === 'A0' ? 'A1' : $ins['final_level'];
      $r = devoirs_call(['a' => 'enroll', 'name' => $ins['name'], 'email' => $ins['email'], 'whatsapp' => $ins['whatsapp'], 'country' => $ins['country'], 'level' => $lvl, 'start' => $start]);
      if (!empty($r['ok'])) { $pdo->prepare('UPDATE inscriptions SET devoirs_token=?, devoirs_start=?, devoirs_error=NULL, updated_at=? WHERE id=?')->execute([$r['token'], $start, date('c'), $ins['id']]); $msg = $ins['name'] . ' est inscrit(e) aux devoirs WhatsApp (' . $lvl . ', début le ' . date('d/m/Y', strtotime($start)) . ').'; }
      else { $pdo->prepare('UPDATE inscriptions SET devoirs_error=? WHERE id=?')->execute([mb_substr((string)($r['err'] ?? 'erreur'), 0, 300), $ins['id']]); $msg = 'Inscription aux devoirs impossible : ' . ($r['err'] ?? 'erreur'); }
    } else $msg = 'Valide d\'abord le niveau final, puis choisis la date de début (il faut aussi un e-mail).';
    $tab = 'inscriptions';
  } elseif ($a === 'wa_secret' && preg_match('/^[a-f0-9]{40}$/', (string)($_POST['secret'] ?? ''))) {
    set_setting('wa_secret', (string)$_POST['secret']); $msg = 'Clé WhatsApp et IA enregistrée.'; $tab = 'tests';
  } elseif ($a === 'test_new' && $s('name') !== '' && test_def((string)($_POST['level'] ?? ''))) {
    $tok = new_token();
    $pdo->prepare('INSERT INTO test_invites(token, level, name, whatsapp, email, created_at) VALUES(?,?,?,?,?,?)')
      ->execute([$tok, strtolower((string)$_POST['level']), $s('name'), preg_replace('/\D/', '', $s('whatsapp', 30)), $s('email'), date('c')]);
    $msg = 'Test créé pour ' . $s('name') . '. Envoie-lui le lien ci-dessous.'; $tab = 'tests'; $_GET['id'] = (string)$pdo->lastInsertId();
  } elseif ($a === 'test_ai') {
    $q = $pdo->prepare('SELECT * FROM test_invites WHERE id=?'); $q->execute([(int)$_POST['id']]); $inv = $q->fetch();
    if ($inv && ($def = test_def($inv['level']))) {
      $W = $def['writing'];
      $r = wa_call(['_fn' => 'ai-test-writing', 'level' => $def['level'], 'words' => $W['words'][0] . '-' . $W['words'][1],
        'subject' => $W['title'] . "\n" . $W['intro'] . "\n- " . implode("\n- ", $W['points']) . "\n" . $W['outro'],
        'criteria' => array_map(fn($c) => ['label' => $c[0], 'max' => $c[1]], $W['criteria']), 'text' => $inv['writing']]);
      if (!empty($r['ok'])) { $pdo->prepare('UPDATE test_invites SET ai_json=? WHERE id=?')->execute([json_encode($r, JSON_UNESCAPED_UNICODE), $inv['id']]); $msg = 'Proposition de l\'IA prête : vérifie et ajuste les notes.'; }
      else $msg = 'IA indisponible : ' . ($r['err'] ?? 'erreur') . '. Tu peux noter toi-même.';
    }
    $tab = 'tests'; $_GET['id'] = (string)(int)$_POST['id'];
  } elseif ($a === 'test_save' || $a === 'test_publish') {
    $q = $pdo->prepare('SELECT * FROM test_invites WHERE id=?'); $q->execute([(int)$_POST['id']]); $inv = $q->fetch();
    if ($inv && $inv['submitted_at'] && ($def = test_def($inv['level']))) {
      $clip = fn($arr, $crit) => array_map(fn($c, $i) => max(0, min((float)$c[1], round((float)str_replace(',', '.', (string)($arr[$i] ?? 0)) * 2) / 2)), $crit, array_keys($crit));
      $ws = $clip((array)($_POST['w'] ?? []), $def['writing']['criteria']); $ss = $clip((array)($_POST['sp'] ?? []), $def['speaking']['criteria']);
      $total = (int)round($inv['grammar_score'] + $inv['vocab_score'] + array_sum($ws) + array_sum($ss));
      $verdict = $total >= $def['pass'] ? 'Réussi' : 'À retravailler';
      $pdo->prepare("UPDATE test_invites SET writing_scores=?, speaking_scores=?, comment=?, speaking_comment=?, total=?, verdict=?, status=CASE WHEN published_at IS NULL THEN 'corrigé' ELSE status END WHERE id=?")
        ->execute([json_encode($ws), json_encode($ss), mb_substr(trim((string)($_POST['comment'] ?? '')), 0, 3000), mb_substr(trim((string)($_POST['speaking_comment'] ?? '')), 0, 3000), $total, $verdict, $inv['id']]);
      $msg = 'Correction enregistrée : ' . $total . '/100 (' . $verdict . ').';
      if ($a === 'test_publish') {
        $link = 'https://smartenglishlearningcenter.com/resultat/?t=' . $inv['token'];
        $first = explode(' ', trim($inv['name']))[0];
        $okMail = false;
        if (filter_var($inv['email'], FILTER_VALIDATE_EMAIL)) {
          $body = "Bonjour $first,\n\nTon test de fin de niveau " . $def['level'] . " est corrigé.\nTa note : $total/100 — " . ($verdict === 'Réussi' ? 'Bravo, tu as validé le niveau ' . $def['level'] . ' ! 🎉' : 'Niveau à retravailler. Courage, on continue ensemble 💪') . "\n\nVoir le détail et les commentaires de Coach Olivier :\n$link\n\nSmart English Learning Center · by Coach Olivier\nWhatsApp : +225 01 53 23 10 90\n";
          $okMail = @mail($inv['email'], '=?UTF-8?B?' . base64_encode('Ton résultat — Test de fin de niveau ' . $def['level'] . ' · SELC') . '?=', $body,
            "From: Smart English Learning Center <academy@smartenglishlearningcenter.com>\r\nReply-To: academy@smartenglishlearningcenter.com\r\nContent-Type: text/plain; charset=UTF-8\r\n");
        }
        $wa = 'non envoyé';
        if ($inv['whatsapp'] && setting('wa_secret')) {
          $r = wa_call(['action' => 'send_template', 'to' => $inv['whatsapp'], 'name' => 'resultat_test_niveau', 'lang' => 'fr', 'components' => [
            ['type' => 'body', 'parameters' => array_map(fn($x) => ['type' => 'text', 'text' => (string)$x], [$first, $def['level'], $total])],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [['type' => 'text', 'text' => $inv['token']]]]]]);
          $wa = !empty($r['ok']) ? 'envoyé' : 'échec : ' . mb_substr((string)($r['body']['error']['message'] ?? $r['err'] ?? 'erreur'), 0, 120);
        }
        $pdo->prepare("UPDATE test_invites SET published_at=COALESCE(published_at, ?), status='publié', sent_email=?, sent_wa=? WHERE id=?")->execute([date('c'), $okMail ? 1 : 0, $wa, $inv['id']]);
        $msg .= ' Résultat publié. E-mail : ' . ($okMail ? 'envoyé' : 'non envoyé') . ' · WhatsApp : ' . $wa . '.';
      }
    }
    $tab = 'tests'; $_GET['id'] = (string)(int)$_POST['id'];
  } elseif ($a === 'test_reopen') {
    $pdo->prepare("UPDATE test_invites SET submitted_at=NULL, started_at=NULL, status='envoyé', answers=NULL, writing=NULL, audio=NULL, grammar_score=NULL, vocab_score=NULL, ai_json=NULL, writing_scores=NULL, speaking_scores=NULL, total=NULL, verdict=NULL, published_at=NULL WHERE id=?")->execute([(int)$_POST['id']]);
    $msg = 'Test rouvert : l\'étudiant peut le refaire avec le même lien.'; $tab = 'tests';
  } elseif ($a === 'suspend' || $a === 'reactivate') {
    $q = $pdo->prepare('SELECT s.*, i.devoirs_token FROM students s LEFT JOIN inscriptions i ON i.id=s.inscription_id WHERE s.id=?'); $q->execute([(int)$_POST['id']]); $st = $q->fetch();
    if ($st) {
      $newGroup = ($a === 'reactivate' && (int)($_POST['group_id'] ?? 0)) ? (int)$_POST['group_id'] : (int)$st['group_id'];
      $start = null;
      if ($a === 'reactivate' && $newGroup !== (int)$st['group_id']) { $g = $pdo->prepare('SELECT starts_on FROM groups WHERE id=?'); $g->execute([$newGroup]); $start = $g->fetchColumn() ?: null; }
      $r = ['ok' => true];
      if ($st['devoirs_token']) $r = devoirs_call(['a' => 'status', 'token' => $st['devoirs_token'], 'action' => $a === 'suspend' ? 'pause' : 'resume', 'starts_on' => $start]);
      if (!empty($r['ok'])) {
        if ($a === 'suspend') { $pdo->prepare('UPDATE students SET suspended=1, suspended_at=? WHERE id=?')->execute([date('c'), $st['id']]); $msg = '⏸️ ' . $st['name'] . ' est suspendu(e) : plus d\'exercices à partir de la prochaine séance.'; }
        else { $pdo->prepare('UPDATE students SET suspended=0, suspended_at=NULL, group_id=? WHERE id=?')->execute([$newGroup ?: null, $st['id']]); $msg = '▶️ ' . $st['name'] . ' est réactivé(e)' . ($newGroup !== (int)$st['group_id'] ? ' dans le groupe ' . (string)$pdo->query('SELECT name FROM groups WHERE id=' . (int)$newGroup)->fetchColumn() : '') . ' : les exercices reprennent à la prochaine séance.'; }
        if (!$st['devoirs_token']) $msg .= ' (Cet étudiant n\'a pas de devoirs en ligne : seule la liste de présence change.)';
      } else $msg = '⚠️ Le système des devoirs n\'a pas répondu : ' . ($r['err'] ?? 'erreur') . '. Rien n\'a changé, réessaie.';
    }
    $tab = 'paiements';
  } elseif ($a === 'fee_save') {
    $sid0 = (int)$_POST['id'];
    $st0 = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['fee_start'] ?? '')) ? $_POST['fee_start'] : null;
    if (preg_replace('/\D/', '', (string)($_POST['fee_monthly'] ?? '')) === '') $pdo->prepare('UPDATE students SET fee_monthly=NULL, fee_start=COALESCE(?, fee_start) WHERE id=?')->execute([$st0, $sid0]);
    else fee_save_from_post($pdo, $sid0, $st0);
    $pdo->prepare('UPDATE students SET fee_note=? WHERE id=?')->execute([$s('fee_note', 200), $sid0]);
    $msg = 'Montant enregistré.'; $tab = 'paiements';
  } elseif ($a === 'pay_add') {
    $amt = (int)preg_replace('/\D/', '', (string)($_POST['amount'] ?? ''));
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['paid_on'] ?? '')) ? $_POST['paid_on'] : date('Y-m-d');
    if ($amt > 0) { $pdo->prepare('INSERT INTO payments(student_id,paid_on,amount,note,created_at) VALUES(?,?,?,?,?)')->execute([(int)$_POST['id'], $d, $amt, $s('note', 200), date('c')]); $msg = 'Paiement de ' . number_format($amt, 0, ',', ' ') . ' F enregistré.'; }
    $tab = 'paiements';
  } elseif ($a === 'pay_del') {
    $pdo->prepare('DELETE FROM payments WHERE id=?')->execute([(int)$_POST['pid']]); $msg = 'Paiement supprimé.'; $tab = 'paiements';
  } elseif ($a === 'cpay_add') {
    $amt = (int)preg_replace('/\D/', '', (string)($_POST['amount_other'] ?? '') ?: (string)($_POST['amount'] ?? ''));
    $mo = preg_match('/^\d{4}-\d{2}$/', (string)($_POST['month'] ?? '')) ? $_POST['month'] : date('Y-m');
    $d = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['paid_on'] ?? '')) ? $_POST['paid_on'] : date('Y-m-d');
    $cg = (int)($_POST['group_id'] ?? 0);
    if ($cg) { $gq = $pdo->prepare('SELECT name, individual, coach_id FROM groups WHERE id=?'); $gq->execute([$cg]); $gr = $gq->fetch();
      if ($gr) { if ($gr['individual'] && trim((string)($_POST['amount_other'] ?? '')) === '') $amt = 40000; if ($s('label') === '') $_POST['label'] = $gr['name']; if (!(int)$_POST['coach_id'] && $gr['coach_id']) $_POST['coach_id'] = $gr['coach_id']; } }
    if ($amt > 0 && (int)$_POST['coach_id']) { $pdo->prepare('INSERT INTO coach_payments(coach_id,paid_on,month,amount,label,created_at) VALUES(?,?,?,?,?,?)')->execute([(int)$_POST['coach_id'], $d, $mo, $amt, $s('label', 200), date('c')]); $msg = 'Paiement coach enregistré.'; }
    $tab = 'paiements';
  } elseif ($a === 'cpay_del') {
    $pdo->prepare('DELETE FROM coach_payments WHERE id=?')->execute([(int)$_POST['pid']]); $msg = 'Paiement coach supprimé.'; $tab = 'paiements';
  } elseif ($a === 'prosp_status') {
    $st = (string)($_POST['status'] ?? '');
    if (in_array($st, ['à contacter', 'contacté', 'test envoyé', 'pas intéressé'], true)) {
      $pdo->prepare('UPDATE prospects SET status=?, updated_at=?, contacted_at=CASE WHEN ?=\'contacté\' THEN COALESCE(contacted_at, ?) ELSE contacted_at END, test_sent_at=CASE WHEN ?=\'test envoyé\' THEN ? ELSE test_sent_at END WHERE id=?')
        ->execute([$st, date('c'), $st, date('c'), $st, date('c'), (int)$_POST['id']]);
    }
    if (isset($_POST['note'])) $pdo->prepare('UPDATE prospects SET note=? WHERE id=?')->execute([$s('note', 500), (int)$_POST['id']]);
    $tab = 'prospects';
  } elseif ($a === 'insc_archiver') {
    $pdo->prepare("UPDATE inscriptions SET status=CASE status WHEN 'archivé' THEN 'nouveau' ELSE 'archivé' END, updated_at=? WHERE id=?")->execute([date('c'), (int)$_POST['id']]);
    $tab = 'inscriptions';
  } elseif ($a === 'student_add' && $s('name') !== '') {
    $pdo->prepare('INSERT INTO students(name,whatsapp,group_id) VALUES(?,?,?)')->execute([$s('name'), $s('whatsapp', 30), (int)$_POST['group_id'] ?: null]);
    $msg = 'Étudiant ajouté.'; $tab = 'etudiants';
  } elseif ($a === 'student_save') {
    $pdo->prepare('UPDATE students SET name=?,whatsapp=?,group_id=?,active=? WHERE id=?')->execute([$s('name'), $s('whatsapp', 30), (int)$_POST['group_id'] ?: null, empty($_POST['active']) ? 0 : 1, (int)$_POST['id']]);
    $msg = 'Étudiant mis à jour.'; $tab = 'etudiants';
  }
}

$coaches = $pdo->query('SELECT * FROM coaches ORDER BY active DESC, name')->fetchAll();
$coachName = []; foreach ($coaches as $c) $coachName[$c['id']] = $c['name'];
$groups = $pdo->query('SELECT * FROM groups ORDER BY active DESC, name')->fetchAll();
$groupName = []; foreach ($groups as $g) $groupName[$g['id']] = $g['name'];

// ---------- Export du mois (Paiements) ----------
$mois = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['mois'] ?? '')) ? $_GET['mois'] : date('Y-m');
if ($tab === 'paiements' && ($_GET['export'] ?? '') === 'csv') {
  header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="SELC-comptabilite-' . $mois . '.csv"');
  $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
  fputcsv($o, ['Type', 'Date', 'Nom', 'Groupe / libellé', 'Note', 'Entrée (F CFA)', 'Sortie (F CFA)'], ';');
  $q = $pdo->prepare('SELECT p.*, s.name, s.group_id FROM payments p JOIN students s ON s.id=p.student_id WHERE substr(p.paid_on,1,7)=? ORDER BY p.paid_on'); $q->execute([$mois]);
  $in = 0; foreach ($q as $r) { $in += $r['amount']; fputcsv($o, ['Étudiant', date('d/m/Y', strtotime($r['paid_on'])), $r['name'], $groupName[$r['group_id']] ?? '', $r['note'], $r['amount'], ''], ';'); }
  $q = $pdo->prepare('SELECT * FROM coach_payments WHERE month=? ORDER BY paid_on'); $q->execute([$mois]);
  $out = 0; foreach ($q as $r) { $out += $r['amount']; fputcsv($o, ['Coach', date('d/m/Y', strtotime($r['paid_on'])), $coachName[$r['coach_id']] ?? '?', $r['label'], '', '', $r['amount']], ';'); }
  fputcsv($o, [], ';'); fputcsv($o, ['TOTAL', '', '', '', '', $in, $out], ';'); fputcsv($o, ['RESTE (entrées - sorties)', '', '', '', '', $in - $out, ''], ';');
  exit;
}

if (isset($_GET['piece'])) {
  $q = $pdo->prepare('SELECT id_file FROM coaches WHERE id=?'); $q->execute([(int)$_GET['piece']]); $fn = basename((string)$q->fetchColumn());
  $path = data_dir() . '/coachs/' . $fn;
  if ($fn && is_file($path)) { header('Content-Type: ' . (new finfo(FILEINFO_MIME_TYPE))->file($path)); header('Content-Disposition: inline; filename="' . $fn . '"'); readfile($path); exit; }
  http_response_code(404); exit('Pièce introuvable.');
}

page_head('Administration');
echo '<h1>Tableau de bord des cours</h1>';
echo '<nav class="tabs">';
$nNew = (int)$pdo->query("SELECT COUNT(*) FROM inscriptions WHERE status='nouveau'")->fetchColumn();
$nT = (int)$pdo->query("SELECT COUNT(*) FROM test_invites WHERE status='rendu'")->fetchColumn();
$nP = (int)$pdo->query("SELECT COUNT(*) FROM prospects WHERE status='à contacter'")->fetchColumn();
foreach (['bord' => 'Tableau de bord', 'prospects' => 'Prospects' . ($nP ? " ($nP)" : ''), 'inscriptions' => 'Inscriptions' . ($nNew ? " ($nNew)" : ''), 'tests' => 'Tests' . ($nT ? " ($nT)" : ''), 'rapports' => 'Rapports', 'groupes' => 'Groupes', 'etudiants' => 'Étudiants', 'devoirs' => 'Devoirs', 'paiements' => 'Paiements', 'coachs' => 'Coachs'] as $k => $l)
  echo '<a class="' . ($tab === $k ? 'on' : '') . '" href="' . h($u(['tab' => $k])) . '">' . $l . '</a>';
echo '</nav>';
if ($msg) echo '<div class="flash">' . h($msg) . '</div>';

$pill = function (?int $rate): string {
  if ($rate === null) return '<span class="pill g">—</span>';
  $c = $rate >= 80 ? 'v' : ($rate >= 50 ? 'o' : 'r');
  return '<span class="pill ' . $c . '">' . $rate . ' %</span>';
};

// ---------- Tableau de bord ----------
if ($tab === 'bord') {
  [$mon, $sun] = week_bounds($_GET['w'] ?? null);
  $today = date('Y-m-d'); $upTo = min($sun, $today);
  $prev = date('Y-m-d', strtotime($mon . ' -7 days')); $next = date('Y-m-d', strtotime($mon . ' +7 days'));
  echo '<p><a class="btn petit clair" href="' . h($u(['w' => $prev])) . '">← Semaine précédente</a> <b>Semaine du ' . h(date('d/m', strtotime($mon))) . ' au ' . h(date('d/m/Y', strtotime($sun))) . '</b> <a class="btn petit clair" href="' . h($u(['w' => $next])) . '">Semaine suivante →</a></p>';

  $sess = $pdo->prepare('SELECT * FROM sessions WHERE group_id=? AND date BETWEEN ? AND ?');
  $rowsHtml = ''; $tPlanned = 0; $tDone = 0; $tMissing = 0; $missingList = [];
  foreach ($groups as $g) {
    if (!$g['active']) continue;
    $planned = $upTo >= $mon ? planned_dates($g, $mon, $upTo) : [];
    $sess->execute([$g['id'], $mon, $sun]); $done = []; foreach ($sess->fetchAll() as $s) $done[$s['date']] = $s;
    $late = 0; $short = 0; $ok = 0; $cancel = 0;
    foreach ($done as $s) {
      if ($s['cancelled']) { $cancel++; continue; }
      $ok++;
      if (minutes($s['start_time']) > minutes($g['start_time']) + SELC_LATE_MIN) $late++;
      if (minutes($s['end_time']) - minutes($s['start_time']) < SELC_SHORT_MIN) $short++;
    }
    $miss = 0;
    foreach ($planned as $pd) {
      if (isset($done[$pd])) continue;
      $due = strtotime($pd . ' ' . $g['end_time']) + SELC_REPORT_DELAY_H * 3600;
      if (time() > $due) { $miss++; $missingList[] = [$pd, $g]; }
    }
    $tPlanned += count($planned); $tDone += $ok; $tMissing += $miss;
    $rowsHtml .= '<tr><td>' . h($g['name']) . '</td><td>' . h($coachName[$g['coach_id']] ?? '—') . '</td><td>' . count($planned) . '</td><td class="ok">' . $ok . '</td><td>' . ($cancel ?: '') . '</td><td class="' . ($miss ? 'ko' : '') . '">' . $miss . '</td><td class="' . ($late ? 'warn' : '') . '">' . $late . '</td><td class="' . ($short ? 'warn' : '') . '">' . $short . '</td></tr>';
  }
  // Étudiants
  $students = $pdo->query('SELECT s.*, g.starts_on FROM students s LEFT JOIN groups g ON g.id=s.group_id WHERE s.active=1 ORDER BY s.name')->fetchAll();
  $stHtml = ''; $risk = 0; $rates = [];
  foreach ($students as $st) {
    $x = student_stats((int)$st['id']);
    if ($x['rate'] !== null) $rates[] = $x['rate'];
    $atRisk = $x['absent_streak'] >= 2 || ($x['rate'] !== null && $x['rate'] < 50);
    if ($atRisk) $risk++;
    $stHtml .= '<tr><td>' . h($st['name']) . ($atRisk ? ' <span class="pill r">À risque</span>' : '') . '</td><td>' . h($groupName[$st['group_id']] ?? '—') . '</td><td>' . $x['present'] . ' / ' . $x['sessions'] . '</td><td>' . $pill($x['rate']) . '</td><td class="' . ($x['absent_streak'] >= 2 ? 'ko' : '') . '">' . $x['absent_streak'] . '</td></tr>';
  }
  $avg = $rates ? (int)round(array_sum($rates) / count($rates)) : null;
  echo '<div class="kpis"><div class="kpi"><b>' . $tDone . ' / ' . $tPlanned . '</b><span>Séances faites / prévues (semaine)</span></div>';
  echo '<div class="kpi" style="border-color:' . ($tMissing ? 'var(--rouge)' : 'var(--vert)') . '"><b>' . $tMissing . '</b><span>Rapports manquants</span></div>';
  echo '<div class="kpi"><b>' . ($avg === null ? '—' : $avg . ' %') . '</b><span>Présence moyenne</span></div>';
  echo '<div class="kpi" style="border-color:' . ($risk ? 'var(--rouge)' : 'var(--vert)') . '"><b>' . $risk . '</b><span>Étudiants à risque</span></div></div>';

  echo '<div class="card"><h2>Coachs et groupes · cette semaine</h2><div class="scroll"><table><tr><th>Groupe</th><th>Coach</th><th>Prévues</th><th>Faites</th><th>Annulées</th><th>Rapports manquants</th><th>Débuts en retard</th><th>Séances courtes</th></tr>' . ($rowsHtml ?: '<tr><td colspan="8" class="muted">Aucun groupe actif.</td></tr>') . '</table></div>';
  echo '<p class="muted">Retard : début plus de ' . SELC_LATE_MIN . ' min après l\'heure prévue. Courte : moins de ' . SELC_SHORT_MIN . ' min. Un rapport est « manquant » ' . SELC_REPORT_DELAY_H . ' h après la fin prévue.</p>';
  if ($missingList) { echo '<p><b>Rapports manquants :</b> '; echo implode(' · ', array_map(fn($m) => h($m[1]['name'] . ' (' . fr_date($m[0]) . ')'), $missingList)); echo '</p>'; }
  echo '</div>';
  echo '<div class="card"><h2>Présence des étudiants · depuis le début</h2><div class="scroll"><table><tr><th>Étudiant</th><th>Groupe</th><th>Présent</th><th>Taux</th><th>Absences de suite</th></tr>' . ($stHtml ?: '<tr><td colspan="6" class="muted">Aucun étudiant.</td></tr>') . '</table></div>';
  echo '<p class="muted">Vert : 80 % et plus · Orange : 50 à 79 % · Rouge : moins de 50 %. À risque : 2 absences de suite ou moins de 50 %.</p></div>';
}

// ---------- Inscriptions ----------
// ---------- Prospects (formulaire « Réserver ma place ») ----------
if ($tab === 'prospects') {
  $show = ($_GET['voir'] ?? '') === 'tout';
  echo '<p>' . ($show ? '<a class="btn petit clair" href="' . h($u(['tab' => 'prospects'])) . '">Masquer « pas intéressé »</a>' : '<a class="btn petit clair" href="' . h($u(['tab' => 'prospects', 'voir' => 'tout'])) . '">Voir aussi « pas intéressé »</a>') . '</p>';
  $rows = $pdo->query("SELECT p.*, (SELECT COUNT(*) FROM inscriptions i WHERE i.whatsapp=p.whatsapp) AS fait FROM prospects p " . ($show ? '' : "WHERE status<>'pas intéressé' ") . "ORDER BY CASE status WHEN 'à contacter' THEN 0 WHEN 'contacté' THEN 1 WHEN 'test envoyé' THEN 2 ELSE 3 END, created_at DESC LIMIT 300")->fetchAll();
  if (!$rows) echo '<div class="card"><p>Aucun prospect pour l\'instant. Ils arrivent ici dès qu\'une personne remplit « Réserver ma place » sur le site.</p></div>';
  $codes = ['Groupe Semaine A' => 'A', 'Groupe Semaine B' => 'B', 'Groupe Week-end' => 'WE', 'Coaching individuel' => 'COACH'];
  foreach ($rows as $r) {
    $pr = explode(' ', trim($r['name']))[0];
    $hello = "Bonjour $pr, c'est Coach Olivier de Smart English Learning Center. Merci pour ta demande de place pour la vague de janvier 2027. Est-ce que tu as quelques minutes pour qu'on en parle ?";
    $lien = 'https://smartenglishlearningcenter.com/test-de-niveau/' . (isset($codes[$r['offer']]) ? '?offre=' . $codes[$r['offer']] : '');
    $test = "Bonjour $pr ! Comme convenu, voici ton test de niveau : $lien\n\nÇa prend 15 minutes (30 questions + un petit oral de 2 minutes). Fais-le dans un endroit calme, ouvre le lien avec Chrome (ou Safari sur iPhone) et autorise le micro. À très vite !";
    $pc = ['à contacter' => 'r', 'contacté' => 'o', 'test envoyé' => 'v', 'pas intéressé' => 'g'][$r['status']] ?? 'g';
    $form = fn($st, $lbl, $cls = 'petit clair') => '<form method="post" action="' . h($u(['tab' => 'prospects'])) . '" style="display:inline"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="prosp_status"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="status" value="' . h($st) . '"><button class="btn ' . $cls . '" type="submit">' . $lbl . '</button></form> ';
    echo '<div class="card"><h2 style="margin-bottom:4px">' . h($r['name']) . ' <span class="pill ' . $pc . '">' . h(ucfirst($r['status'])) . '</span>' . ($r['fait'] ? ' <span class="pill v">Test fait ✓</span>' : '') . '</h2>';
    echo '<p style="margin:4px 0">WhatsApp : <b>+' . h($r['whatsapp']) . '</b> · ' . h($r['offer']) . ' · <i>' . h($r['motivation']) . '</i><br><small>Reçu le ' . h(date('d/m/Y à H:i', strtotime($r['created_at']))) . ($r['test_sent_at'] ? ' · test envoyé le ' . h(date('d/m/Y', strtotime($r['test_sent_at']))) : '') . '</small></p>';
    echo '<p style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">';
    echo '<a class="btn petit" target="_blank" rel="noopener" href="https://wa.me/' . h($r['whatsapp']) . '?text=' . rawurlencode($hello) . '">1. Lui écrire sur WhatsApp</a>';
    echo $form('contacté', 'Marquer « contacté »');
    echo '<a class="btn petit" target="_blank" rel="noopener" href="https://wa.me/' . h($r['whatsapp']) . '?text=' . rawurlencode($test) . '" onclick="var f=this.nextElementSibling;setTimeout(function(){f.submit()},400)">2. Envoyer le test de niveau</a>';
    echo '<form method="post" action="' . h($u(['tab' => 'prospects'])) . '" style="display:none"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="prosp_status"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="status" value="test envoyé"></form>';
    echo $r['status'] === 'pas intéressé' ? $form('à contacter', 'Remettre « à contacter »') : $form('pas intéressé', 'Pas intéressé / pas sérieux');
    echo '</p>';
    echo '<form method="post" action="' . h($u(['tab' => 'prospects'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="prosp_status"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><input type="hidden" name="status" value="' . h($r['status']) . '"><div class="row"><div style="flex:1"><label>Note (après l\'appel)</label><input type="text" name="note" value="' . h((string)$r['note']) . '" placeholder="Ex. : rappeler samedi, veut le week-end…"></div></div><p><button class="btn petit clair" type="submit">Enregistrer la note</button></p></form></div>';
  }
}

if ($tab === 'inscriptions') {
  $show = ($_GET['voir'] ?? '') === 'tout';
  $rows = $pdo->query("SELECT * FROM inscriptions " . ($show ? '' : "WHERE status='nouveau' ") . "ORDER BY CASE status WHEN 'nouveau' THEN 0 WHEN 'validé' THEN 1 ELSE 2 END, created_at DESC LIMIT 200")->fetchAll();
  echo '<p>' . ($show ? '<a class="btn petit clair" href="' . h($u(['tab' => 'inscriptions'])) . '">Voir seulement les nouvelles</a>' : '<a class="btn petit clair" href="' . h($u(['tab' => 'inscriptions', 'voir' => 'tout'])) . '">Voir aussi les validées et archivées</a>') . '</p>';
  $reMsg = "Bonjour ! 🎉 La vague de janvier 2027 arrive. Pour continuer avec nous, réinscris-toi en 1 minute ici : https://smartenglishlearningcenter.com/reinscription/ — Coach Olivier valide ton niveau et ton groupe, puis tes exercices arrivent sur WhatsApp. Smart English Learning Center · by Coach Olivier";
  echo '<div class="card" style="padding:14px 18px"><b>♻️ Lien de réinscription des anciens :</b> <code>https://smartenglishlearningcenter.com/reinscription/</code> · <a target="_blank" rel="noopener" href="https://wa.me/?text=' . rawurlencode($reMsg) . '">Partager sur WhatsApp</a></div>';
  if (!setting('devoirs_secret')) echo '<div class="card"><form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="devoirs_secret"><label>Clé de liaison des devoirs (installation)</label><input type="text" name="secret" autocomplete="off"><p><button class="btn petit" type="submit">Enregistrer</button></p></form></div>';
  $gopts = '<option value="">— Choisis —</option>'; foreach ($groups as $g) if ($g['active']) $gopts .= '<option value="' . (int)$g['id'] . '">' . h($g['name']) . ($g['starts_on'] ? ' (début ' . h(date('d/m', strtotime($g['starts_on']))) . ')' : '') . '</option>';
  echo '<details class="card"' . (($_GET['ancien'] ?? '') ? ' open' : '') . '><summary style="cursor:pointer"><b>➕ Ajouter un ancien apprenant</b> <span class="muted">(sans test : il passe directement au niveau que tu choisis)</span></summary>';
  echo '<form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '" style="margin-top:12px"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="ancien_add"><div class="row">';
  echo '<div><label>Nom et prénom</label><input type="text" name="name" required></div>';
  echo '<div><label>WhatsApp</label><div style="display:flex;gap:6px"><select name="ind" style="width:105px"><option value="225">🇨🇮 +225</option><option value="221">🇸🇳 +221</option><option value="223">🇲🇱 +223</option><option value="226">🇧🇫 +226</option><option value="224">🇬🇳 +224</option></select><input type="tel" name="whatsapp" placeholder="07 00 00 00 00" required></div></div>';
  echo '<div><label>E-mail <small class="muted">(le même qu\'avant si possible : il garde son historique)</small></label><input type="email" name="email" required></div>';
  echo '<div><label>Niveau (nouveau niveau)</label><select name="level" required><option value="">—</option><option>A1</option><option>A2</option><option>B1</option><option>B2</option><option>C1</option></select></div>';
  echo '<div><label>Groupe</label><select name="group_id">' . $gopts . '</select></div>';
  echo '<div><label>Début des exercices <small class="muted">(vide = date de début du groupe)</small></label><input type="date" name="start"></div>';
  echo fee_fields(null, 0);
  echo '</div><p><button class="btn" type="submit">Inscrire et activer ses exercices WhatsApp</button></p><p class="muted">Il apparaît dans son groupe (présences, paiements, suivi des devoirs) et reçoit ses exercices par WhatsApp à partir de la date de début. La première semaine est la semaine de présentation, puis la Leçon 1.</p></form></details>';
  if (!$rows) echo '<div class="card"><p class="muted">Aucune nouvelle inscription. Liens à partager : nouveaux → <code>https://smartenglishlearningcenter.com/test-de-niveau/</code> · anciens → <code>https://smartenglishlearningcenter.com/reinscription/</code></p></div>';
  foreach ($rows as $r) {
    $pillc = $r['status'] === 'nouveau' ? 'r' : ($r['status'] === 'validé' ? 'v' : 'g');
    $re = str_starts_with((string)$r['offer'], 'Réinscription');
    $welcome = $r['status'] === 'validé' ? ' <a class="btn petit" target="_blank" rel="noopener" href="' . h(welcome_wa($r['name'], $r['whatsapp'], $r['devoirs_token'] ? 'https://smartenglishlearningcenter.com/exercices/?t=' . $r['devoirs_token'] : null)) . '">📄 Envoyer charte + kit d\'accueil</a>' : '';
    echo '<div class="card"><h2 style="margin-top:0">' . h($r['name']) . ' <span class="pill ' . $pillc . '">' . h(ucfirst($r['status'])) . '</span>' . ($re ? ' <span class="pill o">♻️ Ancien apprenant</span>' : '') . $welcome . '</h2>';
    echo '<p style="margin:0 0 8px">📱 <a href="https://wa.me/' . h($r['whatsapp']) . '" target="_blank" rel="noopener">+' . h($r['whatsapp']) . '</a> · ✉️ ' . h($r['email']) . ' · 📍 ' . h($r['city'] . ', ' . $r['country']) . '<br>Formule : <b>' . h($r['offer']) . '</b> · Inscrit le ' . h(date('d/m/Y H:i', strtotime($r['created_at']))) . '</p>';
    if ($re) echo '<p style="margin:0 0 8px">Niveau qu\'il va commencer (selon lui) : <b>' . h($r['suggested_level'] ?: 'ne sait pas') . '</b>' . ($r['final_level'] ? ' · Niveau validé : <b class="ok">' . h($r['final_level']) . '</b>' : '') . ($r['note'] ? '<br><i>' . h($r['note']) . '</i>' : '') . '</p>';
    else echo '<p style="margin:0 0 8px">Questionnaire : <b>' . ($r['score'] === null ? 'non fait' : (int)$r['score'] . ' / 30') . '</b> · Niveau suggéré : <b>' . h($r['suggested_level']) . '</b>' . ($r['final_level'] ? ' · Niveau final : <b class="ok">' . h($r['final_level']) . '</b>' : '') . '</p>';
    if ($re) {} elseif ($r['audio_file']) echo '<p style="margin:0 0 8px">🎙️ Enregistrement oral' . ($r['audio_seconds'] ? ' (' . floor($r['audio_seconds'] / 60) . ' min ' . ($r['audio_seconds'] % 60) . ' s)' : '') . ' :</p><audio controls preload="none" style="width:100%" src="' . h($u(['audio' => $r['id']])) . '"></audio>';
    else echo '<p class="muted">Pas d\'enregistrement oral.</p>';
    echo '<form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="insc_valider"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><div class="row">';
    echo '<div><label>Niveau final *</label><select name="final_level" required><option value="">—</option>';
    $preL = $r['final_level'] ?: ($re ? (string)$r['suggested_level'] : '');
    foreach (['A0', 'A1', 'A2', 'B1', 'B2', 'C1'] as $l) echo '<option' . ($preL === $l ? ' selected' : '') . '>' . $l . '</option>';
    echo '</select></div><div><label>Groupe</label><select name="group_id"><option value="">— plus tard —</option>';
    $cur = $r['student_id'] ? (int)$pdo->query('SELECT group_id FROM students WHERE id=' . (int)$r['student_id'])->fetchColumn() : 0;
    foreach ($groups as $g) if ($g['active']) echo '<option value="' . (int)$g['id'] . '"' . ($cur === (int)$g['id'] ? ' selected' : '') . '>' . h($g['name']) . '</option>';
    $defStart = $r['devoirs_start'] ?: max(date('Y-m-d', strtotime('+1 day')), '2027-01-06');
    $stFee = $r['student_id'] ? $pdo->query('SELECT fee_monthly, fee_insc FROM students WHERE id=' . (int)$r['student_id'])->fetch() : null;
    echo '</select></div><div><label>Début des cours / exercices</label><input type="date" name="start" value="' . h($defStart) . '"></div>' . fee_fields($stFee['fee_monthly'] ?? offer_monthly($r['offer']), $stFee ? (int)$stFee['fee_insc'] : ($re ? 0 : 10000)) . '</div>';
    echo '<label style="display:flex;gap:8px;align-items:center;font-weight:600;margin:6px 0"><input type="checkbox" name="activer" value="1"' . ($r['devoirs_token'] ? '' : ' checked') . ' style="width:auto"> ' . ($r['devoirs_token'] ? 'Réactiver / mettre à jour ses exercices WhatsApp (déjà actifs)' : 'Activer ses exercices WhatsApp en même temps') . '</label>';
    echo '<label>Note (privée)</label><input type="text" name="note" maxlength="500" value="' . h($r['note']) . '" placeholder="Ex. bonne aisance, grammaire fragile">';
    echo '<p><button class="btn rouge" type="submit">' . ($r['status'] === 'validé' ? 'Mettre à jour' : 'Valider') . '</button></p></form>';
    if ($r['status'] === 'validé') {
      echo '<div style="background:var(--gris);padding:12px;margin:8px 0"><b>📲 Devoirs par WhatsApp</b>';
      if ($r['devoirs_token']) {
        $ex = 'https://smartenglishlearningcenter.com/exercices/?t=' . $r['devoirs_token'];
        $wa = 'https://wa.me/' . $r['whatsapp'] . '?text=' . rawurlencode('Bonjour ' . explode(' ', trim($r['name']))[0] . ' ! Bienvenue chez SELC 🎉 Voici ton lien personnel pour tes exercices (garde-le, ne le partage pas) : ' . $ex . ' — Smart English Learning Center · by Coach Olivier');
        echo '<p style="margin:6px 0" class="ok">✅ Inscrit(e) — début le ' . h(date('d/m/Y', strtotime($r['devoirs_start']))) . '. Les messages partiront automatiquement lun · mer · ven à 6h30.</p><p style="margin:6px 0">Lien exercices : <code>' . h($ex) . '</code><br><a href="' . h($wa) . '" target="_blank" rel="noopener">Envoyer le lien sur WhatsApp</a></p>';
      }
      if ($r['devoirs_error']) echo '<p class="ko" style="margin:6px 0">' . h($r['devoirs_error']) . '</p>';
      $def = $r['devoirs_start'] ?: date('Y-m-d', strtotime('next monday'));
      echo '<form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="insc_devoirs"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><div class="row"><div><label>Premier jour de devoirs</label><input type="date" name="start" value="' . h($def) . '"></div></div><p><button class="btn" type="submit">' . ($r['devoirs_token'] ? 'Mettre à jour les devoirs' : 'Inscrire aux devoirs WhatsApp') . '</button></p></form></div>';
    }
    echo '<form method="post" action="' . h($u(['tab' => 'inscriptions'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="insc_archiver"><input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn petit clair" type="submit">' . ($r['status'] === 'archivé' ? 'Remettre en nouveau' : 'Archiver (doublon, pas sérieux…)') . '</button></form></div>';
  }
}

// ---------- Tests de fin de niveau ----------
if ($tab === 'tests') {
  $levels = test_levels();
  if (!setting('wa_secret')) echo '<div class="card"><form method="post" action="' . h($u(['tab' => 'tests'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="wa_secret"><label>Clé WhatsApp + IA (installation)</label><input type="text" name="secret" autocomplete="off"><p><button class="btn petit" type="submit">Enregistrer</button></p></form></div>';
  $id = (int)($_GET['id'] ?? 0);
  $inv = null; if ($id) { $q = $pdo->prepare('SELECT * FROM test_invites WHERE id=?'); $q->execute([$id]); $inv = $q->fetch(); }
  if ($inv) {
    $def = test_def($inv['level']); $link = 'https://smartenglishlearningcenter.com/test-fin-de-niveau/?t=' . $inv['token'];
    $first = explode(' ', trim($inv['name']))[0];
    echo '<p><a class="btn petit clair" href="' . h($u(['tab' => 'tests'])) . '">← Tous les tests</a></p>';
    echo '<div class="card"><h2 style="margin-top:0">' . h($inv['name']) . ' · ' . h($def['level'] ?? $inv['level']) . ' <span class="pill ' . ($inv['status'] === 'publié' ? 'v' : ($inv['status'] === 'rendu' ? 'r' : 'g')) . '">' . h(ucfirst($inv['status'])) . '</span></h2>';
    echo '<p style="margin:0">📱 ' . h($inv['whatsapp'] ? '+' . $inv['whatsapp'] : '—') . ' · ✉️ ' . h($inv['email'] ?: '—') . '</p>';
    $wa = 'https://wa.me/' . $inv['whatsapp'] . '?text=' . rawurlencode('Bonjour ' . $first . ' ! Voici ton test de fin de niveau ' . ($def['level'] ?? '') . ' 📝 Fais-le dans un endroit calme, avec ton téléphone (Chrome ou Safari) : ' . $link . ' — Bon courage ! Coach Olivier · Smart English Learning Center');
    echo '<p>Lien du test : <code>' . h($link) . '</code><br>' . ($inv['whatsapp'] ? '<a href="' . h($wa) . '" target="_blank" rel="noopener">Envoyer le lien sur WhatsApp</a>' : '') . '</p>';
    if (!$inv['coach_token']) { $inv['coach_token'] = new_token(); $pdo->prepare('UPDATE test_invites SET coach_token=? WHERE id=?')->execute([$inv['coach_token'], $inv['id']]); }
    $clink = 'https://smartenglishlearningcenter.com/coach/corrige.php?c=' . $inv['coach_token'];
    $cnum = (string)$pdo->query("SELECT c.whatsapp FROM students st JOIN groups g ON g.id=st.group_id JOIN coaches c ON c.id=g.coach_id WHERE replace(replace(st.whatsapp,'+',''),' ','')=" . $pdo->quote((string)$inv['whatsapp']) . " LIMIT 1")->fetchColumn();
    $cwa = 'https://wa.me/' . $cnum . '?text=' . rawurlencode('Bonjour Coach ! Voici le corrigé du test de fin de niveau ' . ($def['level'] ?? '') . ' de ' . $inv['name'] . ', pour suivre avec lui/elle pendant le test (les réponses sont dans le même ordre que sur son téléphone) : ' . $clink . "\n\nCe lien est réservé au coach : ne le partage pas avec l'étudiant. Coach Olivier");
    echo '<p style="background:#FFF4E5;padding:10px 12px;border-radius:6px">👨‍🏫 <b>Lien coach (corrigé)</b> : <code>' . h($clink) . '</code><br><a href="' . h($cwa) . '" target="_blank" rel="noopener">Envoyer au coach sur WhatsApp</a> · <a href="' . h($clink) . '" target="_blank" rel="noopener">Ouvrir</a><br><small class="muted">Ne l\'envoie jamais à l\'étudiant : il contient les bonnes réponses.</small></p></div>';
    if ($inv['submitted_at'] && $def) {
      [$g, $v, $det] = test_scores($def, json_decode((string)$inv['answers'], true) ?: []);
      $ai = json_decode((string)$inv['ai_json'], true) ?: [];
      $ws = json_decode((string)$inv['writing_scores'], true); $ss = json_decode((string)$inv['speaking_scores'], true);
      echo '<div class="kpis"><div class="kpi"><b>' . $g . ' / ' . count($def['grammar']) . '</b><span>Grammar (auto)</span></div><div class="kpi"><b>' . $v . ' / ' . count($def['vocabulary']) . '</b><span>Vocabulary (auto)</span></div><div class="kpi"><b>' . ($inv['total'] !== null ? (int)$inv['total'] . ' / 100' : '—') . '</b><span>Total ' . h($inv['verdict'] ?? '') . '</span></div></div>';
      echo '<div class="card"><details><summary>Voir les erreurs de grammaire et de vocabulaire</summary><div class="scroll"><table><tr><th>Partie</th><th>Question</th><th>Réponse</th><th>Bonne réponse</th></tr>';
      foreach (['grammar' => 'Grammar', 'vocabulary' => 'Vocabulary'] as $k => $lab) foreach ($det[$k] as $i => $d) if (!$d['ok']) echo '<tr><td>' . $lab . ' ' . ($i + 1) . '</td><td>' . h($d['q']) . '</td><td class="ko">' . h($d['given']) . '</td><td class="ok">' . h($d['right']) . '</td></tr>';
      echo '</table></div></details></div>';
      echo '<form method="post" action="' . h($u(['tab' => 'tests'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="id" value="' . (int)$inv['id'] . '">';
      $W = $def['writing']; $nw = str_word_count((string)$inv['writing']);
      echo '<div class="card"><h2>✍️ Writing /25</h2><p class="muted">' . h($W['title']) . ' · ' . $nw . ' mots (demandé : ' . $W['words'][0] . '-' . $W['words'][1] . ')</p><p style="white-space:pre-line;background:var(--gris);padding:12px">' . h($inv['writing']) . '</p>';
      if ($ai) { echo '<p><b>Proposition de l\'IA</b></p>'; foreach ($ai['corrections'] ?? [] as $c) echo '<p style="margin:4px 0">❌ <s>' . h($c['original']) . '</s> → ✅ <b>' . h($c['corrected']) . '</b> <span class="muted">' . h($c['explanation']) . '</span></p>'; }
      echo '<div class="row">';
      foreach ($W['criteria'] as $i => $c) { $val = $ws[$i] ?? ($ai['scores'][$i]['score'] ?? ''); echo '<div><label>' . h($c[0]) . ' /' . $c[1] . '</label><input type="number" step="0.5" min="0" max="' . $c[1] . '" name="w[' . $i . ']" value="' . h((string)$val) . '"' . (isset($ai['scores'][$i]['reason']) ? ' title="' . h($ai['scores'][$i]['reason']) . '"' : '') . '></div>'; }
      echo '</div><p><button class="btn petit clair" type="submit" name="a" value="test_ai">' . ($ai ? '🔁 Refaire la proposition IA' : '🤖 Proposition de correction IA') . '</button></p></div>';
      echo '<div class="card"><h2>🎙️ Speaking /25</h2>';
      $aud = json_decode((string)$inv['audio'], true) ?: [];
      foreach ($def['speaking']['questions'] as $i => $qq) echo '<p style="margin:10px 0 4px"><b>' . ($i + 1) . '. ' . h($qq[0]) . '</b> <span class="muted">' . (isset($aud[$i]['sec']) ? floor($aud[$i]['sec'] / 60) . ' min ' . ($aud[$i]['sec'] % 60) . ' s' : '') . '</span></p><audio controls preload="none" style="width:100%" src="' . h($u(['taudio' => $inv['id'], 'q' => $i])) . '"></audio>';
      echo '<div class="row" style="margin-top:10px">';
      foreach ($def['speaking']['criteria'] as $i => $c) echo '<div><label>' . h($c[0]) . ' /' . $c[1] . '</label><input type="number" step="0.5" min="0" max="' . $c[1] . '" name="sp[' . $i . ']" value="' . h((string)($ss[$i] ?? '')) . '"></div>';
      echo '</div><label style="margin-top:10px;display:block"><b>Ton commentaire sur le speaking</b> (affiché à l\'étudiant)</label><textarea name="speaking_comment" rows="4" style="width:100%" placeholder="Ex. : Bonne prononciation, mais travaille le passé simple à l\'oral…">' . h((string)($inv['speaking_comment'] ?? '')) . '</textarea></div>';
      $com = $inv['comment'] ?? ($ai['comment'] ?? '');
      echo '<div class="card"><h2>💬 Ton commentaire général pour l\'étudiant</h2><textarea name="comment" rows="5" style="width:100%">' . h($com) . '</textarea>';
      echo '<p><button class="btn" type="submit" name="a" value="test_save">Enregistrer</button> <button class="btn rouge" type="submit" name="a" value="test_publish">' . ($inv['published_at'] ? 'Mettre à jour et renvoyer' : 'Valider et envoyer le résultat') . '</button></p>';
      if ($inv['published_at']) echo '<p class="muted">Publié le ' . h(date('d/m/Y H:i', strtotime($inv['published_at']))) . ' · e-mail : ' . ($inv['sent_email'] ? 'envoyé' : 'non envoyé') . ' · WhatsApp : ' . h($inv['sent_wa'] ?? '—') . ' · <a href="https://smartenglishlearningcenter.com/resultat/?t=' . h($inv['token']) . '" target="_blank" rel="noopener">voir la page résultat</a></p>';
      echo '</div></form>';
      echo '<form method="post" action="' . h($u(['tab' => 'tests'])) . '" onsubmit="return confirm(\'Effacer ses réponses et lui permettre de refaire le test ?\')"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="test_reopen"><input type="hidden" name="id" value="' . (int)$inv['id'] . '"><button class="btn petit clair" type="submit">Rouvrir le test (effacer ses réponses)</button></form>';
    } else echo '<p class="muted">L\'étudiant n\'a pas encore envoyé son test.</p>';
  } else {
    echo '<div class="card"><h2>Envoyer un test de fin de niveau</h2><form method="post" action="' . h($u(['tab' => 'tests'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="test_new"><div class="row"><div><label>Nom complet</label><input type="text" name="name" required></div><div><label>WhatsApp (avec indicatif)</label><input type="text" name="whatsapp" placeholder="225 07 00 00 00 00"></div><div><label>E-mail</label><input type="email" name="email"></div><div><label>Test</label><select name="level">';
    foreach ($levels as $k => $d) echo '<option value="' . h($k) . '">' . h($d['title']) . ' (' . h($d['subtitle']) . ')</option>';
    echo '</select></div></div><p><button class="btn rouge" type="submit">Créer le lien du test</button></p></form><p class="muted">Tests disponibles : ' . h(implode(', ', array_map(fn($d) => $d['level'], $levels))) . '</p></div>';
    $rows = $pdo->query("SELECT * FROM test_invites ORDER BY CASE status WHEN 'rendu' THEN 0 WHEN 'corrigé' THEN 1 WHEN 'commencé' THEN 2 WHEN 'envoyé' THEN 3 ELSE 4 END, created_at DESC LIMIT 200")->fetchAll();
    echo '<div class="card"><h2>Tests</h2><div class="scroll"><table><tr><th>Étudiant</th><th>Niveau</th><th>Statut</th><th>Note</th><th></th></tr>';
    if (!$rows) echo '<tr><td colspan="5" class="muted">Aucun test pour l\'instant.</td></tr>';
    foreach ($rows as $r) echo '<tr><td>' . h($r['name']) . '</td><td>' . h(strtoupper($r['level'])) . '</td><td><span class="pill ' . ($r['status'] === 'publié' ? 'v' : ($r['status'] === 'rendu' ? 'r' : ($r['status'] === 'corrigé' ? 'o' : 'g'))) . '">' . h(ucfirst($r['status'])) . '</span></td><td>' . ($r['total'] !== null ? (int)$r['total'] . '/100' : '') . '</td><td><a class="btn petit' . ($r['status'] === 'rendu' ? '' : ' clair') . '" href="' . h($u(['tab' => 'tests', 'id' => $r['id']])) . '">' . ($r['status'] === 'rendu' ? 'Corriger' : 'Ouvrir') . '</a></td></tr>';
    echo '</table></div></div>';
  }
}

// ---------- Rapports ----------
if ($tab === 'rapports') {
  $rs = $pdo->query('SELECT s.*, (SELECT COUNT(*) FROM attendance a WHERE a.session_id=s.id AND a.present=1) p, (SELECT COUNT(*) FROM attendance a WHERE a.session_id=s.id) n FROM sessions s ORDER BY s.date DESC, s.id DESC LIMIT 80')->fetchAll();
  echo '<div class="card"><h2>Derniers rapports</h2><div class="scroll"><table><tr><th>Date</th><th>Groupe</th><th>Coach</th><th>Horaires</th><th>Présents</th><th>Leçon</th><th>Commentaire</th></tr>';
  if (!$rs) echo '<tr><td colspan="7" class="muted">Aucun rapport pour l\'instant.</td></tr>';
  foreach ($rs as $r) {
    $hor = $r['cancelled'] ? '<span class="pill g">Annulé</span>' : h($r['start_time'] . '–' . $r['end_time']);
    echo '<tr><td>' . h(fr_date($r['date'])) . '</td><td>' . h($groupName[$r['group_id']] ?? '?') . '</td><td>' . h($coachName[$r['coach_id']] ?? '—') . '</td><td>' . $hor . '</td><td>' . ($r['cancelled'] ? '' : (int)$r['p'] . ' / ' . (int)$r['n']) . '</td><td>' . h($r['lesson']) . '</td><td>' . nl2br(h($r['comment'])) . '</td></tr>';
  }
  echo '</table></div></div>';
}

// ---------- Groupes ----------
if ($tab === 'groupes') {
  $edit = null; if (isset($_GET['id'])) foreach ($groups as $g) if ((int)$g['id'] === (int)$_GET['id']) $edit = $g;
  $e = $edit ?: ['id' => 0, 'name' => '', 'coach_id' => null, 'days' => '', 'start_time' => '20:30', 'end_time' => '22:00', 'starts_on' => '', 'active' => 1, 'individual' => 0];
  $days = array_map('intval', explode(',', (string)$e['days']));
  echo '<div class="card"><h2>' . ($edit ? 'Modifier le groupe' : 'Nouveau groupe') . '</h2><form method="post" action="' . h($u(['tab' => 'groupes'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="group_save"><input type="hidden" name="id" value="' . (int)$e['id'] . '">';
  echo '<div class="row"><div><label for="gn">Nom</label><input type="text" id="gn" name="name" required value="' . h($e['name']) . '" placeholder="Ex. Groupe Semaine A · A1"></div><div><label for="gc">Coach</label><select id="gc" name="coach_id"><option value="">—</option>';
  foreach ($coaches as $c) echo '<option value="' . (int)$c['id'] . '"' . ((int)$e['coach_id'] === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
  echo '</select></div></div><label>Jours de cours</label><div class="days">';
  foreach (JOURS as $n => $l) echo '<label><input type="checkbox" name="days[]" value="' . $n . '"' . (in_array($n, $days, true) ? ' checked' : '') . '> ' . $l . '</label>';
  echo '</div><div class="row"><div><label for="gs">Début</label><input type="time" id="gs" name="start_time" value="' . h($e['start_time']) . '"></div><div><label for="ge">Fin</label><input type="time" id="ge" name="end_time" value="' . h($e['end_time']) . '"></div><div><label for="go">Premier cours le</label><input type="date" id="go" name="starts_on" value="' . h($e['starts_on']) . '"></div></div>';
  echo '<label style="display:flex;gap:8px;align-items:center;font-weight:500"><input type="checkbox" name="individual" value="1"' . (!empty($e['individual']) ? ' checked' : '') . '> 👤 Suivi individuel (1 apprenant, coach payé 40 000 F / mois, pas de règle « moins de 3 = fermé »)</label>';
  echo '<label style="display:flex;gap:8px;align-items:center;font-weight:500"><input type="checkbox" name="active" value="1"' . ($e['active'] ? ' checked' : '') . '> Groupe actif</label><p><button class="btn" type="submit">Enregistrer</button>' . ($edit ? ' <a class="btn clair" href="' . h($u(['tab' => 'groupes'])) . '">Annuler</a>' : '') . '</p></form></div>';
  echo '<div class="card"><h2>Groupes</h2><div class="scroll"><table><tr><th>Nom</th><th>Coach</th><th>Jours</th><th>Horaires</th><th>Début</th><th>Étudiants</th><th></th></tr>';
  $cnt = $pdo->prepare('SELECT COUNT(*) FROM students WHERE group_id=? AND active=1');
  foreach ($groups as $g) {
    $cnt->execute([$g['id']]);
    $dl = implode(' · ', array_map(fn($n) => JOURS[(int)$n] ?? '', array_filter(explode(',', $g['days']))));
    echo '<tr><td>' . h($g['name']) . (!empty($g['individual']) ? ' <span class="pill o">👤 Privé</span>' : '') . ($g['active'] ? '' : ' <span class="pill g">Inactif</span>') . '</td><td>' . h($coachName[$g['coach_id']] ?? '—') . '</td><td>' . h($dl) . '</td><td>' . h($g['start_time'] . '–' . $g['end_time']) . '</td><td>' . h($g['starts_on'] ? date('d/m/Y', strtotime($g['starts_on'])) : '') . '</td><td>' . (int)$cnt->fetchColumn() . '</td><td><a class="btn petit clair" href="' . h($u(['tab' => 'groupes', 'id' => $g['id']])) . '">Modifier</a></td></tr>';
  }
  echo '</table></div></div>';
}

// ---------- Étudiants ----------
// ---------- Devoirs (suivi de tous les groupes) ----------
if ($tab === 'devoirs') {
  @set_time_limit(90);
  $all = []; foreach ($groups as $g) if ($g['active']) $all[$g['id']] = $g;
  $gsel = (int)($_GET['g'] ?? 0);
  echo '<p style="display:flex;flex-wrap:wrap;gap:6px"><a class="btn petit' . ($gsel ? ' clair' : '') . '" href="' . h($u(['tab' => 'devoirs'])) . '">Tous les groupes</a>';
  foreach ($all as $g) echo '<a class="btn petit' . ($gsel === (int)$g['id'] ? '' : ' clair') . '" href="' . h($u(['tab' => 'devoirs', 'g' => $g['id']])) . '">' . h($g['name']) . ' · ' . h($coachName[$g['coach_id']] ?? '—') . '</a>';
  echo '</p>';
  $sel = $gsel && isset($all[$gsel]) ? [$gsel => $all[$gsel]] : $all;
  $dd = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['d'] ?? '')) ? $_GET['d'] : '';
  echo staff_devoirs($pdo, $sel, $dd, fn($p) => $u(['tab' => 'devoirs', 'g' => $gsel ?: null, 'd' => $p['d'] ?? '']));
}

// ---------- Paiements (comptabilité) ----------
if ($tab === 'paiements') {
  $F = fn($n) => number_format((int)$n, 0, ',', ' ') . ' F';
  $hid = fn($a) => '<input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="' . $a . '">';
  $grpOpts = function ($cur) use ($groups) { $o = ''; foreach ($groups as $g) if ($g['active'] || (int)$g['id'] === (int)$cur) $o .= '<option value="' . (int)$g['id'] . '"' . ((int)$g['id'] === (int)$cur ? ' selected' : '') . '>' . h($g['name']) . ((int)$g['id'] === (int)$cur ? ' (même groupe)' : '') . '</option>'; return $o ?: '<option value="0">—</option>'; };
  $act = h($u(['tab' => 'paiements', 'mois' => $mois]));
  $moisFr = fn($m) => ['01' => 'janvier', '02' => 'février', '03' => 'mars', '04' => 'avril', '05' => 'mai', '06' => 'juin', '07' => 'juillet', '08' => 'août', '09' => 'septembre', '10' => 'octobre', '11' => 'novembre', '12' => 'décembre'][substr($m, 5, 2)] . ' ' . substr($m, 0, 4);
  $prev = date('Y-m', strtotime($mois . '-01 -1 month')); $next = date('Y-m', strtotime($mois . '-01 +1 month'));
  $q = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE substr(paid_on,1,7)=?'); $q->execute([$mois]); $in = (int)$q->fetchColumn();
  $q = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM coach_payments WHERE month=?'); $q->execute([$mois]); $outc = (int)$q->fetchColumn();
  $studs = $pdo->query('SELECT s.*, (SELECT COALESCE(SUM(amount),0) FROM payments p WHERE p.student_id=s.id) AS paid FROM students s WHERE s.active=1 ORDER BY s.group_id, s.name')->fetchAll();
  $reste = 0; $retard = 0; foreach ($studs as $st) { $fi = fee_info($st); $reste += $fi['rest']; if (!$st['suspended']) $retard += $fi['late']; }
  echo '<p style="display:flex;gap:8px;align-items:center;flex-wrap:wrap"><a class="btn petit clair" href="' . h($u(['tab' => 'paiements', 'mois' => $prev])) . '">← ' . h($moisFr($prev)) . '</a><b style="font-size:20px;text-transform:capitalize">' . h($moisFr($mois)) . '</b><a class="btn petit clair" href="' . h($u(['tab' => 'paiements', 'mois' => $next])) . '">' . h($moisFr($next)) . ' →</a> <a class="btn petit" href="' . h($u(['tab' => 'paiements', 'mois' => $mois, 'export' => 'csv'])) . '">⬇️ Exporter le mois (Excel)</a></p>';
  echo '<div class="kpis"><div class="kpi"><b>' . $F($in) . '</b><span>Encaissé ce mois (étudiants)</span></div><div class="kpi"><b>' . $F($outc) . '</b><span>Payé aux coachs (' . h($moisFr($mois)) . ')</span></div><div class="kpi"><b' . ($in - $outc < 0 ? ' class="ko"' : '') . '>' . $F($in - $outc) . '</b><span>Reste du mois</span></div><div class="kpi"><b' . ($retard ? ' class="ko"' : '') . '>' . $F($retard) . '</b><span>En retard aujourd\'hui</span></div><div class="kpi"><b>' . $F($reste) . '</b><span>Reste à encaisser jusqu\'à la fin des formules</span></div></div>';

  $late = array_filter($studs, fn($x) => fee_info($x)['late'] > 0 && !$x['suspended']);
  if ($late) {
    echo '<div class="card"><h2>🔔 À relancer (' . count($late) . ')</h2><p class="muted">Étudiants actifs en retard (inscription + mois commencés non payés). Le bouton ouvre WhatsApp avec un rappel prêt à envoyer.</p>';
    foreach ($late as $x) { $pr = explode(' ', trim($x['name']))[0]; $rest = fee_info($x)['late'];
      $txt = "Bonjour $pr, c'est Coach Olivier de Smart English Learning Center. Petit rappel : il reste " . number_format($rest, 0, ',', ' ') . " F CFA à régler pour ta formation (mois en cours compris). Merci de faire le paiement dès que possible pour continuer à recevoir tes cours et tes exercices. Bonne journée !";
      echo '<p style="margin:6px 0">' . h($x['name']) . ' · en retard de <b class="ko">' . $F($rest) . '</b> ' . ($x['whatsapp'] ? '<a class="btn petit" target="_blank" rel="noopener" href="https://wa.me/' . h(preg_replace('/\D/', '', $x['whatsapp'])) . '?text=' . rawurlencode($txt) . '">💬 Relancer sur WhatsApp</a>' : '<span class="muted">(pas de WhatsApp)</span>') . '</p>'; }
    echo '</div>';
  }
  echo '<datalist id="mensualites"><option value="20000"><option value="25000"><option value="30000"><option value="40000"><option value="50000"><option value="60000"></datalist>';
  echo '<div class="card"><h2>👩‍🎓 Étudiants</h2><p class="muted">Pour chaque étudiant : sa <b>mensualité</b> (que tu fixes), les frais d\'inscription, la durée et le mois de début. Le système calcule ce qui est dû à ce jour (inscription + mois commencés) et le retard. Ajoute chaque paiement reçu.</p><div class="scroll"><table><tr><th>Étudiant</th><th>Groupe</th><th>Tarif</th><th>Payé</th><th>Dû à ce jour</th><th>Statut</th><th>Nouveau paiement</th></tr>';
  $hist = []; foreach ($pdo->query('SELECT * FROM payments ORDER BY paid_on DESC, id DESC') as $p) $hist[$p['student_id']][] = $p;
  foreach ($studs as $st) {
    $fi = fee_info($st);
    $pill = $st['suspended'] ? '<span class="pill r">⏸️ Suspendu</span> ' : '';
    $pill .= !$fi['set'] ? '<span class="pill g">Tarif à fixer</span>' : ($fi['rest'] == 0 ? '<span class="pill v">✅ Tout payé</span>' : ($fi['late'] == 0 ? '<span class="pill v">À jour</span>' : '<span class="pill r">En retard</span>'));
    $fid = 'fee' . (int)$st['id'];
    echo '<tr><td><b>' . h($st['name']) . '</b>';
    if (!empty($hist[$st['id']])) { echo '<details><summary class="muted">' . count($hist[$st['id']]) . ' paiement(s)</summary>'; foreach ($hist[$st['id']] as $p) echo '<form method="post" action="' . $act . '" style="margin:2px 0" onsubmit="return confirm(\'Supprimer ce paiement ?\')">' . $hid('pay_del') . '<input type="hidden" name="pid" value="' . (int)$p['id'] . '">' . h(date('d/m/Y', strtotime($p['paid_on']))) . ' · <b>' . $F($p['amount']) . '</b>' . ($p['note'] ? ' · ' . h($p['note']) : '') . ' <button class="btn petit clair" type="submit" title="Supprimer">✕</button></form>'; echo '</details>'; }
    echo '</td><td>' . h($groupName[$st['group_id']] ?? '—') . '</td>';
    echo '<td><form id="' . $fid . '" method="post" action="' . $act . '" style="display:flex;flex-wrap:wrap;gap:4px;align-items:center">' . $hid('fee_save') . '<input type="hidden" name="id" value="' . (int)$st['id'] . '"><input type="text" inputmode="numeric" name="fee_monthly" list="mensualites" value="' . h((string)($st['fee_monthly'] ?? '')) . '" placeholder="/ mois" title="Mensualité" style="width:85px"><input type="text" inputmode="numeric" name="fee_insc" value="' . h((string)($st['fee_insc'] ?? '')) . '" placeholder="inscr." title="Frais d\'inscription" style="width:70px"><input type="number" name="fee_months" value="' . (int)($st['fee_months'] ?: 6) . '" min="1" max="24" title="Durée en mois" style="width:55px"><input type="date" name="fee_start" value="' . h((string)($st['fee_start'] ?? '')) . '" title="Début" style="width:130px"><input type="text" name="fee_note" value="' . h((string)$st['fee_note']) . '" placeholder="note" style="width:80px"><button class="btn petit clair" type="submit">OK</button></form>' . ($fi['set'] && $fi['monthly'] ? '<small class="muted">' . $F($fi['monthly']) . '/mois · total ' . $F($fi['total']) . '</small>' : '') . '</td>';
    echo '<td>' . $F($st['paid']) . '</td><td>' . (!$fi['set'] ? '—' : $F($fi['due']) . ($fi['late'] ? '<br><b class="ko">retard ' . $F($fi['late']) . '</b>' : '')) . '</td><td>' . $pill . ($st['suspended']
      ? '<form method="post" action="' . $act . '" style="margin-top:6px">' . $hid('reactivate') . '<input type="hidden" name="id" value="' . (int)$st['id'] . '"><select name="group_id" style="max-width:150px" title="Groupe au retour">' . $grpOpts($st['group_id']) . '</select> <button class="btn petit" type="submit">▶️ Réactiver</button></form>'
      : '<form method="post" action="' . $act . '" style="margin-top:6px" onsubmit="return confirm(\'Suspendre ' . h(addslashes($st['name'])) . ' ? Il ne recevra plus d\\\'exercices.\')">' . $hid('suspend') . '<input type="hidden" name="id" value="' . (int)$st['id'] . '"><button class="btn petit clair" type="submit">⏸️ Suspendre</button></form>') . '</td>';
    echo '<td><form method="post" action="' . $act . '" style="display:flex;gap:4px;flex-wrap:wrap">' . $hid('pay_add') . '<input type="hidden" name="id" value="' . (int)$st['id'] . '"><input type="text" inputmode="numeric" name="amount" placeholder="Montant" required style="width:95px"><input type="date" name="paid_on" value="' . date('Y-m-d') . '" style="width:140px"><input type="text" name="note" placeholder="note" style="width:90px"><button class="btn petit" type="submit">+ Ajouter</button></form></td></tr>';
  }
  if (!$studs) echo '<tr><td colspan="7" class="muted">Aucun étudiant actif. Ajoute-les dans l\'onglet Étudiants (ou valide une inscription).</td></tr>';
  echo '</table></div></div>';

  $copts = ''; foreach ($coaches as $c) if ($c['active']) $copts .= '<option value="' . (int)$c['id'] . '">' . h($c['name']) . '</option>';
  echo '<div class="card"><h2>👨‍🏫 Paiements des coachs</h2><form method="post" action="' . $act . '">' . $hid('cpay_add') . '<div class="row"><div><label>Coach</label><select name="coach_id" required>' . $copts . '</select></div><div><label>Montant</label><select name="amount"><option value="75000">75 000 F (groupe)</option><option value="60000">60 000 F (groupe)</option><option value="40000">40 000 F (formation privée)</option></select></div><div><label>Groupe / suivi (facultatif)</label><select name="group_id" onchange="var o=this.options[this.selectedIndex];if(o.dataset.ind==\'1\'){this.form.amount.value=\'40000\'}if(o.value&&!this.form.label.value)this.form.label.value=o.text.replace(/^👤 /,\'\')"><option value="">—</option>' . implode('', array_map(fn($g) => '<option value="' . (int)$g['id'] . '" data-ind="' . (int)!empty($g['individual']) . '">' . h((!empty($g['individual']) ? '👤 ' : '') . $g['name']) . '</option>', array_filter($groups, fn($g) => $g['active']))) . '</select></div><div><label>Autre montant (facultatif)</label><input type="text" inputmode="numeric" name="amount_other" placeholder="ex. 30000"></div><div><label>Pour quoi</label><input type="text" name="label" placeholder="ex. Groupe Semaine A / Privé M. Koné"></div><div><label>Mois concerné</label><input type="month" name="month" value="' . h($mois) . '"></div><div><label>Payé le</label><input type="date" name="paid_on" value="' . date('Y-m-d') . '"></div></div><p><button class="btn" type="submit">+ Enregistrer le paiement coach</button></p></form>';
  $q = $pdo->prepare('SELECT * FROM coach_payments WHERE month=? ORDER BY paid_on, id'); $q->execute([$mois]); $cp = $q->fetchAll();
  if ($cp) { echo '<div class="scroll"><table><tr><th>Coach</th><th>Pour quoi</th><th>Payé le</th><th>Montant</th><th></th></tr>'; foreach ($cp as $r) echo '<tr><td>' . h($coachName[$r['coach_id']] ?? '?') . '</td><td>' . h($r['label']) . '</td><td>' . h(date('d/m/Y', strtotime($r['paid_on']))) . '</td><td><b>' . $F($r['amount']) . '</b></td><td><form method="post" action="' . $act . '" onsubmit="return confirm(\'Supprimer ce paiement coach ?\')">' . $hid('cpay_del') . '<input type="hidden" name="pid" value="' . (int)$r['id'] . '"><button class="btn petit clair" type="submit">✕</button></form></td></tr>'; echo '</table></div>'; }
  else echo '<p class="muted">Aucun paiement coach pour ' . h($moisFr($mois)) . '.</p>';
  echo '</div>';
}

if ($tab === 'etudiants') {
  $opts = function ($sel) use ($groups) { $o = '<option value="">—</option>'; foreach ($groups as $g) $o .= '<option value="' . (int)$g['id'] . '"' . ((int)$sel === (int)$g['id'] ? ' selected' : '') . '>' . h($g['name']) . '</option>'; return $o; };
  echo '<div class="card"><h2>Ajouter un étudiant</h2><form method="post" action="' . h($u(['tab' => 'etudiants'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="student_add"><div class="row"><div><label for="sn">Nom complet</label><input type="text" id="sn" name="name" required></div><div><label for="sw">WhatsApp</label><input type="text" id="sw" name="whatsapp" placeholder="+225…"></div><div><label for="sg">Groupe</label><select id="sg" name="group_id">' . $opts(null) . '</select></div></div><p><button class="btn" type="submit">Ajouter</button></p></form></div>';
  $sts = $pdo->query('SELECT * FROM students ORDER BY active DESC, name')->fetchAll();
  echo '<div class="card" style="padding:14px 18px"><b>📄 Documents apprenants :</b> <a href="../documents/charte-de-l-apprenant-selc.pdf" target="_blank" rel="noopener">Charte de l\'apprenant</a> · <a href="../documents/kit-d-accueil-apprenant-selc.pdf" target="_blank" rel="noopener">Kit d\'accueil</a> — le bouton 📄 de chaque étudiant les lui envoie sur WhatsApp.</div>';
  echo '<div class="card"><h2>Étudiants</h2><div class="scroll"><table><tr><th>Nom</th><th>WhatsApp</th><th>Niveau</th><th>Groupe</th><th>Actif</th><th></th><th>Docs</th></tr>';
  if (!$sts) echo '<tr><td colspan="6" class="muted">Aucun étudiant.</td></tr>';
  foreach ($sts as $st) {
    $f = 'f' . (int)$st['id'];
    echo '<tr><td><input form="' . $f . '" type="text" name="name" value="' . h($st['name']) . '"></td><td><input form="' . $f . '" type="text" name="whatsapp" value="' . h($st['whatsapp']) . '"></td><td>' . h($st['level'] ?? '') . '</td><td><select form="' . $f . '" name="group_id">' . $opts($st['group_id']) . '</select></td><td><input form="' . $f . '" type="checkbox" name="active" value="1"' . ($st['active'] ? ' checked' : '') . ' aria-label="Actif"></td><td><form id="' . $f . '" method="post" action="' . h($u(['tab' => 'etudiants'])) . '"><input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="student_save"><input type="hidden" name="id" value="' . (int)$st['id'] . '"><button class="btn petit" type="submit">Enregistrer</button></form></td><td>' . ($st['whatsapp'] ? '<a class="btn petit" target="_blank" rel="noopener" title="Envoyer la charte et le kit d\'accueil" href="' . h(welcome_wa($st['name'], $st['whatsapp'])) . '">📄</a>' : '') . '</td></tr>';
  }
  echo '</table></div></div>';
}

// ---------- Coachs ----------
if ($tab === 'coachs') {
  $hidC = fn($a, $id = 0) => '<input type="hidden" name="t" value="' . h($t) . '"><input type="hidden" name="a" value="' . $a . '">' . ($id ? '<input type="hidden" name="id" value="' . (int)$id . '">' : '');
  echo '<div class="card" style="padding:14px 18px"><form method="post" action="' . h($u(['tab' => 'coachs'])) . '" style="display:flex;gap:8px;align-items:end;flex-wrap:wrap">' . $hidC('rccm') . '<div><label>N° RCCM de SELC (affiché dans les contrats)</label><input type="text" name="rccm" value="' . h(setting('rccm') ?? '') . '" placeholder="CI-ABJ-…"></div><button class="btn petit clair" type="submit">Enregistrer</button> <a href="../documents/charte-du-coach-selc.pdf" target="_blank" rel="noopener">📄 Charte du coach (PDF)</a></form></div>';
  echo '<div class="card"><h2>Ajouter un coach</h2><form method="post" action="' . h($u(['tab' => 'coachs'])) . '">' . $hidC('coach_add') . '<div class="row"><div><label for="cn">Nom</label><input type="text" id="cn" name="name" required></div><div><label for="cw">WhatsApp</label><input type="tel" id="cw" name="whatsapp" placeholder="07 00 00 00 00 (ou +221…)"></div><div><label for="ce">E-mail</label><input type="email" id="ce" name="email"></div></div><p><button class="btn" type="submit">Ajouter</button></p></form></div>';
  echo '<div class="card"><h2>Coachs et liens personnels</h2><p class="muted">Envoie à chaque coach SON lien (rapports de séance + devoirs de ses groupes). Ne le partage pas : quiconque a le lien peut remplir des rapports à son nom. Mets son numéro WhatsApp pour que le bouton ouvre directement sa conversation.</p>';
  foreach ($coaches as $c) {
    $link = base_url() . '?t=' . $c['token'];
    $txt = 'Bonjour ' . $c['name'] . ' ! Voici ton lien personnel SELC (garde-le pour toi) : ' . $link . "\n\n📝 Rapports de séance : remplis-le après chaque cours.\n📚 Devoirs de mes groupes : les exercices du jour de tes apprenants, qui a rendu, et leurs corrections.\n\nCoach Olivier";
    $wa = 'https://wa.me/' . ($c['whatsapp'] ?: '') . '?text=' . rawurlencode($txt);
    $ng = 0; foreach ($groups as $g) if ((int)$g['coach_id'] === (int)$c['id'] && $g['active']) $ng++;
    echo '<div style="border-top:1px solid #E1E6F5;padding:12px 0"><form method="post" action="' . h($u(['tab' => 'coachs'])) . '">' . $hidC('coach_save', $c['id']) . '<div class="row"><div><label>Nom</label><input type="text" name="name" value="' . h($c['name']) . '" required></div><div><label>WhatsApp</label><input type="tel" name="whatsapp" value="' . h($c['whatsapp'] ? '+' . $c['whatsapp'] : '') . '" placeholder="à ajouter"></div><div><label>E-mail</label><input type="email" name="email" value="' . h((string)$c['email']) . '"></div><div><label>Tarif (contrat)</label><select name="rate"><option value="75000"' . ((int)$c['rate'] !== 60000 ? ' selected' : '') . '>75 000 F · coach d\'avant 2027</option><option value="60000"' . ((int)$c['rate'] === 60000 ? ' selected' : '') . '>60 000 F · recruté en 2027</option></select></div><div><label>Début du contrat</label><input type="date" name="contract_start" value="' . h((string)($c['contract_start'] ?: '2027-01-15')) . '"></div></div>';
    echo '<p style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0"><button class="btn petit clair" type="submit">Enregistrer</button> <a class="btn petit" href="' . h($wa) . '" target="_blank" rel="noopener">💬 Envoyer son lien sur WhatsApp' . ($c['whatsapp'] ? '' : ' (choisir le contact)') . '</a> ' . ($c['active'] ? '' : '<span class="pill g">Inactif</span>') . ' <span class="muted">' . $ng . ' groupe(s)</span></p></form>';
    $clink = base_url() . 'contrat.php?t=' . $c['token'];
    $ctxt = 'Bonjour ' . $c['name'] . ' ! Bienvenue dans l\'équipe SELC 🎉' . "\n\n📄 La Charte du coach SELC : https://smartenglishlearningcenter.com/documents/charte-du-coach-selc.pdf\n✍️ Ton contrat de prestation, déjà rempli avec tes informations : " . $clink . "\n\nLis la charte, complète ce qui manque dans le contrat (date de naissance, adresse, pièce d'identité) et signe en ligne. Tu pourras télécharger ton exemplaire en PDF.\n\nCoach Olivier";
    echo '<p style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:4px 0">' . ($c['signed_at'] ? '<span class="pill v">✅ Contrat signé le ' . h(date('d/m/Y', strtotime($c['signed_at']))) . '</span> <a href="' . h($clink) . '" target="_blank" rel="noopener">Voir le contrat</a>' . ($c['id_file'] ? ' · <a href="' . h($u(['piece' => $c['id']])) . '" target="_blank" rel="noopener">Pièce d\'identité</a>' : ' · <span class="muted">pas de pièce d\'identité</span>') . ' <form method="post" action="' . h($u(['tab' => 'coachs'])) . '" style="display:inline" onsubmit="return confirm(\'Annuler la signature ? Le coach devra signer à nouveau.\')">' . $hidC('contrat_reset', $c['id']) . '<button class="btn petit clair" type="submit">Annuler la signature</button></form>' : '<span class="pill o">Contrat non signé</span> <a href="' . h($clink) . '" target="_blank" rel="noopener">Aperçu du contrat</a>') . ' <a class="btn petit" href="' . h('https://wa.me/' . ($c['whatsapp'] ?: '') . '?text=' . rawurlencode($ctxt)) . '" target="_blank" rel="noopener">📄 Envoyer charte + contrat sur WhatsApp</a></p>';
    echo '<p style="margin:0"><code>' . h($link) . '</code></p><p style="display:flex;gap:6px;margin:6px 0 0">';
    foreach (['coach_token' => 'Nouveau lien', 'coach_toggle' => $c['active'] ? 'Désactiver' : 'Réactiver'] as $act => $lab)
      echo '<form method="post" action="' . h($u(['tab' => 'coachs'])) . '">' . $hidC($act, $c['id']) . '<button class="btn petit clair" type="submit">' . $lab . '</button></form>';
    echo '</p></div>';
  }
  if (!$coaches) echo '<p class="muted">Aucun coach.</p>';
  echo '</div>';
}
page_foot();
