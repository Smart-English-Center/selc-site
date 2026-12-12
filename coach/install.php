<?php
// Installation : crée la base et le lien administrateur, une seule fois.
require __DIR__ . '/lib.php';
page_head('Installation');
if (setting('admin_token')) { echo '<div class="card"><h1>Déjà installé</h1><p>L\'outil est déjà en place. Le lien administrateur a été envoyé lors de l\'installation.</p></div>'; page_foot(); exit; }
$tok = new_token();
set_setting('admin_token', $tok);
set_setting('installed_at', date('c'));
$link = base_url() . 'admin.php?t=' . $tok;
@mail(SELC_ALERT_TO, '=?UTF-8?B?' . base64_encode('Ton lien administrateur — Suivi des cours SELC') . '?=', "Voici ton lien administrateur (garde-le pour toi) :\n" . $link . "\n", "From: Suivi des cours SELC <academy@smartenglishlearningcenter.com>\r\nContent-Type: text/plain; charset=UTF-8\r\n");
echo '<div class="card"><h1>Installation terminée</h1><p>Ton lien administrateur (garde-le pour toi, il est aussi envoyé à ' . h(SELC_ALERT_TO) . ') :</p><p><code>' . h($link) . '</code></p></div>';
page_foot();
