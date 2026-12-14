<?php
// Suivi des cours SELC — bibliothèque commune (base SQLite hors du dossier public).
declare(strict_types=1);
date_default_timezone_set('Africa/Abidjan');

const SELC_ALERT_TO = 'academy@smartenglishlearningcenter.com';
const SELC_LATE_MIN = 5;      // retard toléré au démarrage (minutes)
const SELC_SHORT_MIN = 60;    // une séance de moins de 60 min est « courte »
const SELC_REPORT_DELAY_H = 2; // rapport attendu au plus tard 2 h après la fin prévue
const JOURS = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

function data_dir(): string {
  $d = dirname(__DIR__, 2) . '/selc-data';
  if (!is_dir($d)) @mkdir($d, 0750, true);
  return $d;
}

function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  $pdo = new PDO('sqlite:' . data_dir() . '/suivi-cours.sqlite');
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL;');
  $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS coaches (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT, token TEXT NOT NULL UNIQUE, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS groups (id INTEGER PRIMARY KEY, name TEXT NOT NULL, coach_id INTEGER REFERENCES coaches(id), days TEXT NOT NULL DEFAULT '', start_time TEXT NOT NULL DEFAULT '20:30', end_time TEXT NOT NULL DEFAULT '22:00', starts_on TEXT, active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS students (id INTEGER PRIMARY KEY, name TEXT NOT NULL, whatsapp TEXT, group_id INTEGER REFERENCES groups(id), active INTEGER NOT NULL DEFAULT 1);
CREATE TABLE IF NOT EXISTS sessions (id INTEGER PRIMARY KEY, group_id INTEGER NOT NULL REFERENCES groups(id), coach_id INTEGER REFERENCES coaches(id), date TEXT NOT NULL, start_time TEXT, end_time TEXT, lesson TEXT, comment TEXT, cancelled INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL, UNIQUE(group_id, date));
CREATE TABLE IF NOT EXISTS attendance (session_id INTEGER NOT NULL REFERENCES sessions(id) ON DELETE CASCADE, student_id INTEGER NOT NULL REFERENCES students(id), present INTEGER NOT NULL, PRIMARY KEY(session_id, student_id));
CREATE TABLE IF NOT EXISTS alerts_sent (k TEXT PRIMARY KEY, at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS inscriptions (id INTEGER PRIMARY KEY, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, name TEXT NOT NULL, whatsapp TEXT NOT NULL UNIQUE, email TEXT, country TEXT, city TEXT, offer TEXT, consent_wa INTEGER NOT NULL DEFAULT 0, score INTEGER, suggested_level TEXT, audio_file TEXT, audio_seconds INTEGER, status TEXT NOT NULL DEFAULT 'nouveau', final_level TEXT, student_id INTEGER, note TEXT);
SQL);
  $cols = array_column($pdo->query('PRAGMA table_info(students)')->fetchAll(), 'name');
  foreach (['email' => 'TEXT', 'level' => 'TEXT', 'inscription_id' => 'INTEGER'] as $c => $t)
    if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE students ADD COLUMN $c $t");
  $icols = array_column($pdo->query('PRAGMA table_info(inscriptions)')->fetchAll(), 'name');
  foreach (['devoirs_token' => 'TEXT', 'devoirs_start' => 'TEXT', 'devoirs_error' => 'TEXT'] as $c => $t)
    if (!in_array($c, $icols, true)) $pdo->exec("ALTER TABLE inscriptions ADD COLUMN $c $t");
  return $pdo;
}

function setting(string $k): ?string {
  $s = db()->prepare('SELECT v FROM settings WHERE k=?'); $s->execute([$k]);
  $v = $s->fetchColumn(); return $v === false ? null : $v;
}
function set_setting(string $k, string $v): void {
  db()->prepare('INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v')->execute([$k, $v]);
}
function new_token(): string { return bin2hex(random_bytes(16)); }
function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function base_url(): string {
  $host = $_SERVER['HTTP_HOST'] ?? 'smartenglishlearningcenter.com';
  return 'https://' . $host . '/coach/';
}

function require_admin(): string {
  $t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
  $admin = setting('admin_token');
  if (!$admin || !hash_equals($admin, $t)) { http_response_code(403); exit('Accès refusé.'); }
  return $t;
}
function coach_by_token(string $t): ?array {
  if (!preg_match('/^[a-f0-9]{32}$/', $t)) return null;
  $s = db()->prepare('SELECT * FROM coaches WHERE token=? AND active=1'); $s->execute([$t]);
  return $s->fetch() ?: null;
}

/** Séances prévues d'un groupe entre deux dates (incluses), selon ses jours. */
function planned_dates(array $g, string $from, string $to): array {
  $days = array_filter(array_map('intval', explode(',', $g['days'])));
  if (!$days) return [];
  $out = []; $d = new DateTime(max($from, $g['starts_on'] ?: $from)); $end = new DateTime($to);
  while ($d <= $end) { if (in_array((int)$d->format('N'), $days, true)) $out[] = $d->format('Y-m-d'); $d->modify('+1 day'); }
  return $out;
}
function minutes(?string $hm): ?int {
  if (!$hm || !preg_match('/^(\d{1,2}):(\d{2})$/', $hm, $m)) return null;
  return (int)$m[1] * 60 + (int)$m[2];
}
function week_bounds(?string $any = null): array {
  $d = new DateTime($any ?: 'today');
  $mon = (clone $d)->modify('monday this week'); $sun = (clone $mon)->modify('+6 days');
  return [$mon->format('Y-m-d'), $sun->format('Y-m-d')];
}
function fr_date(string $ymd): string {
  $d = new DateTime($ymd);
  return JOURS[(int)$d->format('N')] . ' ' . $d->format('d/m');
}

/** Présence d'un étudiant sur les séances rapportées depuis une date. */
function student_stats(int $sid, string $from = '2000-01-01'): array {
  $s = db()->prepare('SELECT a.present, s.date FROM attendance a JOIN sessions s ON s.id=a.session_id WHERE a.student_id=? AND s.cancelled=0 AND s.date>=? ORDER BY s.date DESC');
  $s->execute([$sid, $from]);
  $rows = $s->fetchAll(); $n = count($rows); $p = 0; $streak = 0; $counting = true;
  foreach ($rows as $r) { if ($r['present']) { $p++; $counting = false; } elseif ($counting) { $streak++; } }
  return ['sessions' => $n, 'present' => $p, 'rate' => $n ? round(100 * $p / $n) : null, 'absent_streak' => $streak];
}

function send_alert(string $key, string $subject, string $body): bool {
  $s = db()->prepare('SELECT 1 FROM alerts_sent WHERE k=?'); $s->execute([$key]);
  if ($s->fetchColumn()) return false;
  $headers = "From: Suivi des cours SELC <academy@smartenglishlearningcenter.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
  $ok = @mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers);
  db()->prepare('INSERT OR IGNORE INTO alerts_sent(k,at) VALUES(?,?)')->execute([$key, date('c')]);
  return $ok;
}

/** Inscrit l'étudiant dans le système de devoirs (Supabase, fonction « devoirs »). */
const DEVOIRS_API = 'https://fiwliekmvdaszdqoczyj.supabase.co/functions/v1/devoirs';
function devoirs_call(array $body): array {
  $secret = setting('devoirs_secret');
  if (!$secret) return ['ok' => false, 'err' => 'Clé de liaison des devoirs non configurée.'];
  $ch = curl_init(DEVOIRS_API);
  curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(['secret' => $secret] + $body)]);
  $raw = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $cerr = curl_error($ch); curl_close($ch);
  $r = json_decode((string)$raw, true);
  if (!is_array($r)) return ['ok' => false, 'err' => 'Pas de réponse du système de devoirs (' . ($cerr ?: $code) . ').'];
  return $r;
}

function page_head(string $title): void {
  header('X-Robots-Tag: noindex, nofollow');
  header('Referrer-Policy: no-referrer');
  echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">';
  echo '<title>' . h($title) . ' | SELC</title><link rel="icon" href="../assets/logo.jpg">';
  echo '<link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@700;800&family=Inter:wght@400;600;700&display=swap" rel="stylesheet"><link rel="stylesheet" href="suivi.css"></head><body>';
  echo '<header class="top"><img src="../assets/logo.jpg" alt=""><div><b>Suivi des cours</b><span>Smart English Learning Center · by Coach Olivier</span></div></header><main>';
}
function page_foot(): void { echo '</main></body></html>'; }
