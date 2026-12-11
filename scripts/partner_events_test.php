<?php
/* Regression test for "one sponsor card, many events" (partner_events in api/lib.php):
   date normalisation, validation, save/replace, public + admin payloads, the
   planned-event-means-current rule, the old single-initiative migration, and cleanup.

     php scripts/partner_events_test.php

   Runs against the local database and removes everything it creates. */

declare(strict_types=1);

require __DIR__ . '/../api/config.php';
require __DIR__ . '/../api/lib.php';

$fail = 0;
function ok(bool $cond, string $label): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . "\n";
    if (!$cond) $fail++;
}

partners_ensure_schema();
$pdo = db();
$tag = 'ZZ Test Sponsor ' . bin2hex(random_bytes(3));

/* ---- date + normalisation ---- */
ok(partner_event_date('2026') === '2026', 'year-only date is kept');
ok(partner_event_date('2026/11/22') === '2026-11-22', 'slashes become dashes (the Elliot Ifraimoff end date was typed 2026/11/22)');
ok(partner_event_date('2026-2-3') === '2026-02-03', 'single-digit month/day are padded');
ok(partner_event_date('2026-02-31') === null, 'an impossible date is rejected');
ok(partner_event_date('November 2026') === null, 'free text is not a date');

$norm = partner_events_normalize([
    ['title' => 'Thanksgiving 2026 — 500 Turkey Giveaway', 'event_date' => '2026/11/22', 'role' => 'Presenting Sponsor', 'status' => 'completed'],
    ['title' => '500 Toys & 500 Smiles', 'event_date' => '2026-12-23', 'status' => 'planned'],
    ['title' => '   ', 'event_date' => '2026'],
    ['title' => 'Odd values', 'event_date' => '11/22/2026', 'status' => 'weird'],
    'not an array',
]);
ok(count($norm) === 3, 'blank-title rows and non-arrays are dropped');
ok($norm[2]['event_date'] === null && $norm[2]['status'] === null, 'an unparseable date and unknown status become empty, not stored raw');
ok(count(partner_events_normalize(array_fill(0, 80, ['title' => 'x']))) === 40, 'at most 40 events per sponsor');

/* ---- save, read, replace ---- */
$pdo->prepare("INSERT INTO partners (name, category, partner_type, approval_status, status) VALUES (?, 'featured', 'Corporate & Community Impact Sponsor', 'approved', 'published')")->execute([$tag]);
$pid = (int) $pdo->lastInsertId();

partner_events_save($pid, $norm);
$got = partner_events_for([$pid])[$pid] ?? [];
ok(count($got) === 3, 'three events saved on ONE partner card');
ok($got[0]['title'] === '500 Toys & 500 Smiles', 'newest dated event comes first');
ok($got[2]['title'] === 'Odd values', 'an undated event sorts last');

partner_events_save($pid, [$norm[0]]);
ok(count(partner_events_for([$pid])[$pid] ?? []) === 1, 'saving again replaces the list (removed events are gone)');

/* ---- public payload ---- */
$public = array_values(array_filter(partner_public_payload()['partners'], static fn($r) => ($r['name'] ?? '') === $tag));
ok(count($public) === 1, 'the partner appears once in the public payload');
ok(count($public[0]['events'] ?? []) === 1 && $public[0]['events'][0]['role'] === 'Presenting Sponsor', 'public payload carries its events');

$pdo->prepare('UPDATE partners SET end_date = ? WHERE id = ?')->execute(['2020', $pid]);
$cur = array_values(array_filter(partner_public_payload()['partners'], static fn($r) => ($r['name'] ?? '') === $tag))[0];
ok((int) $cur['is_historical'] === 1, 'a past end year with only completed events is historical');
partner_events_save($pid, $norm);
$cur = array_values(array_filter(partner_public_payload()['partners'], static fn($r) => ($r['name'] ?? '') === $tag))[0];
ok((int) $cur['is_historical'] === 0, 'a planned event keeps the card current even with a past end year');

$pdo->prepare("UPDATE partners SET approval_status = 'pending' WHERE id = ?")->execute([$pid]);
ok(!array_filter(partner_public_payload()['partners'], static fn($r) => ($r['name'] ?? '') === $tag), 'an unapproved partner (and its events) stays out of the public payload');

/* ---- migration of the old single initiative ---- */
$pdo->prepare("INSERT INTO partners (name, category, initiative, initiative_status, partner_since, end_date, approval_status, status) VALUES (?, 'featured', '2026 Thanksgiving — 500 Turkey Giveaway', 'completed', '2026', '2026/11/22', 'approved', 'published')")->execute([$tag . ' legacy']);
$lid = (int) $pdo->lastInsertId();
$pdo->exec("DELETE FROM app_meta WHERE meta_key = 'partner_events_20261211'");
partner_events_migrate();
$mig = partner_events_for([$lid])[$lid] ?? [];
ok(count($mig) === 1 && $mig[0]['title'] === '2026 Thanksgiving — 500 Turkey Giveaway', 'old initiative becomes an event');
ok(($mig[0]['event_date'] ?? null) === '2026-11-22' && ($mig[0]['status'] ?? null) === 'completed', 'its date and status carry over');
$left = $pdo->prepare('SELECT initiative FROM partners WHERE id = ?'); $left->execute([$lid]);
ok($left->fetchColumn() === null, 'the old initiative column is cleared so it is not shown twice');
partner_events_migrate();
ok(count(partner_events_for([$lid])[$lid] ?? []) === 1, 'running the migration again does not duplicate events');

/* ---- cleanup ---- */
partner_events_delete([$pid, $lid]);
ok(!(partner_events_for([$pid, $lid])), 'deleting a partner deletes its events');
$pdo->prepare('DELETE FROM partners WHERE id IN (?, ?)')->execute([$pid, $lid]);

echo $fail === 0 ? "\nAll partner-events checks passed.\n" : "\n$fail check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
