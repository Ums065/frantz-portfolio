<?php
/* ============================================================
   Helper functions
   ============================================================ */

declare(strict_types=1);

/** Send a JSON response and stop. */
function json($data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** Read JSON (or form) body as an associative array. */
function body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $json = json_decode($raw, true);
    if (is_array($json)) {
        return $json;
    }
    return $_POST ?: [];
}

/** Trim + return a string field, or '' if missing. */
function field(array $src, string $key): string
{
    return isset($src[$key]) ? trim((string) $src[$key]) : '';
}

/** Validate an email or fail with 422. */
function require_email(string $email): string
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json(['error' => 'A valid email is required.'], 422);
    }
    return strtolower($email);
}

function text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function normalize_text_field(string $value): string
{
    $trimmed = trim($value);
    return preg_replace('/\s+/', ' ', $trimmed) ?? $trimmed;
}

function require_text_field(string $value, string $label, int $minLength = 1): string
{
    $cleaned = normalize_text_field($value);
    if ($cleaned === '') {
        json(['error' => $label . ' is required.'], 422);
    }
    if (text_length($cleaned) < $minLength) {
        json(['error' => $label . ' must be at least ' . $minLength . ' characters.'], 422);
    }
    return $cleaned;
}

function require_name_field(string $value, string $label = 'Full name', int $minLength = 3): string
{
    return require_text_field($value, $label, $minLength);
}

function require_phone(string $phone, string $label = 'Phone number', int $minDigits = 7, int $maxDigits = 15): string
{
    $phone = trim($phone);
    if ($phone === '') {
        json(['error' => $label . ' is required.'], 422);
    }
    if (preg_match('/[A-Za-z]/', $phone)) {
        json(['error' => $label . ' must contain digits only.'], 422);
    }
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    $length = strlen($digits);
    if ($length < $minDigits || $length > $maxDigits) {
        json(['error' => $label . ' must be ' . $minDigits . ' to ' . $maxDigits . ' digits.'], 422);
    }
    return $digits;
}

/** Best-effort client IP ? honors X-Forwarded-For (first hop) then REMOTE_ADDR. */
function client_ip(): ?string
{
    $candidates = [];
    $xff = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
    if ($xff !== '') {
        foreach (explode(',', $xff) as $part) {
            $candidates[] = trim($part);
        }
    }
    $candidates[] = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    foreach ($candidates as $ip) {
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return substr($ip, 0, 45);
        }
    }
    return null;
}

/** Raw User-Agent string (truncated), or null. */
function client_user_agent(): ?string
{
    $ua = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    return $ua !== '' ? substr($ua, 0, 500) : null;
}

/** Currently logged-in user array, or null. */
/** Self-healing: add users.session_version (bumped on password change to evict
 *  other sessions). Idempotent, once per request; fails silently. */
function ensure_session_version_column(): void
{
    static $ready = false;
    if ($ready) return;
    $ready = true;
    try {
        $has = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'session_version'")->fetchColumn();
        if ((int) $has === 0) db()->exec('ALTER TABLE users ADD COLUMN session_version INT NOT NULL DEFAULT 0');
    } catch (Throwable $e) {
        if (app_debug()) error_log('session_version column: ' . $e->getMessage());
    }
}

/**
 * Bump this whenever the schema changes (new table / column / enum). On the first
 * request after a deploy, db_auto_migrate() notices the stored version is behind
 * and runs every *_ensure_schema() once; afterwards it's a single cheap SELECT.
 */
const APP_SCHEMA_VERSION = 20270101; // yyyymmdd + seq — raise on each schema change

/**
 * One-shot, version-gated auto-migration. Runs on app bootstrap: if the DB's
 * recorded schema version is behind the code's APP_SCHEMA_VERSION, it runs all
 * idempotent ensure-schema routines (CREATE TABLE IF NOT EXISTS / add-column
 * guards) then records the new version. Safe to run concurrently (every step is
 * idempotent) and fails OPEN so a migration hiccup never takes the site down.
 */
function db_auto_migrate(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo = db();
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_meta (meta_key VARCHAR(64) NOT NULL PRIMARY KEY, meta_value VARCHAR(255) DEFAULT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $cur = (int) ($pdo->query("SELECT meta_value FROM app_meta WHERE meta_key = 'schema_version' LIMIT 1")->fetchColumn() ?: 0);
        if ($cur >= APP_SCHEMA_VERSION) return; // up to date — cheap path, nothing to do

        // Serialize concurrent deploys so two first-requests don't both migrate.
        $locked = false;
        try { $locked = (bool) $pdo->query("SELECT GET_LOCK('fc_migrate', 5)")->fetchColumn(); } catch (Throwable $e) { /* no lock support → proceed, steps are idempotent */ }
        try {
            // Re-check under the lock in case another request just finished.
            $cur = (int) ($pdo->query("SELECT meta_value FROM app_meta WHERE meta_key = 'schema_version' LIMIT 1")->fetchColumn() ?: 0);
            if ($cur < APP_SCHEMA_VERSION) {
                foreach ([
                    'ensure_session_version_column', 'roles_ensure_enum', 'rate_limit_ensure_schema',
                    'site_visits_ensure_schema', 'gallery_ensure_schema', 'sponsor_ensure_schema',
                    'terms_acceptances_ensure_schema', 'new_school_chat_ensure_schema', 'new_school_scholarship_ensure_schema',
                    'new_school_points_ensure_schema', 'new_school_judge_ensure_schema', 'new_school_workflow_ensure_schema',
                    'new_school_parents_ensure_link_columns', 'partners_ensure_schema', 'business_ensure_schema',
                    'ecosystem_ensure_schema', 'ecosystem_shared_ensure_schema', 'referral_ensure_schema',
                    'mail_queue_ensure_schema', 'password_reset_ensure_schema', 'research_ensure_schema',
                    'sponsor_jobs_ensure_schema', 'events_ensure_schema', 'fellow_ops_ensure_schema',
                    'donations_ensure_schema', 'fellow_school_calls_ensure_schema', 'post_engagement_ensure_schema', 'post_shares_ensure_schema', 'careers_ensure_schema', 'posts_ensure_schema', 'awards_ensure_schema', 'media_handoff_20261204_seed', 'images_ensure_schema', 'images_backfill_uploads', 'press_ensure_schema',
                ] as $fn) {
                    if (function_exists($fn)) {
                        try { $fn(); } catch (Throwable $e) { if (app_debug()) error_log("db_auto_migrate $fn: " . $e->getMessage()); }
                    }
                }
                $pdo->prepare("INSERT INTO app_meta (meta_key, meta_value) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = NOW()")
                    ->execute([(string) APP_SCHEMA_VERSION]);
            }
        } finally {
            if ($locked) { try { $pdo->query("SELECT RELEASE_LOCK('fc_migrate')"); } catch (Throwable $e) { /* ignore */ } }
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('db_auto_migrate: ' . $e->getMessage());
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['uid'])) {
        return null;
    }
    try {
        $stmt = db()->prepare(
            'SELECT id, full_name, email, role, avatar_url, email_verified_at, approval_status,
                    approval_note, approval_reviewed_by_user_id, approval_reviewed_at,
                    created_at, updated_at
             FROM users WHERE id = ?'
        );
        $stmt->execute([$_SESSION['uid']]);
        $u = $stmt->fetch();
        if (!$u) return null;
        // Session invalidation: if this session recorded a version (set at login)
        // and the account's session_version has since been bumped (password reset/
        // change), the session is stale — log it out. Fail-open: sessions that
        // never recorded a version (created before this feature) are grandfathered,
        // and any DB/column error skips the check so nobody is wrongly locked out.
        if (isset($_SESSION['sv'])) {
            try {
                $svq = db()->prepare('SELECT session_version FROM users WHERE id = ?');
                $svq->execute([(int) $_SESSION['uid']]);
                $cur = $svq->fetchColumn();
                if ($cur !== false && (int) $cur !== (int) $_SESSION['sv']) {
                    logout_user();
                    return null;
                }
            } catch (Throwable $e) { /* column may not exist yet — fail open */ }
        }
        return $u;
    } catch (Throwable $e) {
        if (app_debug()) {
            error_log('current_user() failed: ' . $e->getMessage());
        }
        return null;
    }
}

/** Self-healing store for the sliding-window rate limiter. */
function rate_limit_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS rate_limits (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                bucket VARCHAR(140) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_rate_bucket (bucket, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable $e) {
        if (app_debug()) error_log('rate_limit_ensure_schema: ' . $e->getMessage());
    }
    $ready = true;
}

/**
 * Sliding-window rate limit. Sends HTTP 429 and exits when the caller has made
 * >= $max requests to $action within the last $windowSeconds. Keyed on $id
 * (defaults to client IP). Fails OPEN on limiter/database errors so a limiter
 * fault never takes the app down. $windowSeconds/$max are trusted ints (never
 * from user input) so the interval is safe to inline.
 */
function rate_limit(string $action, int $max, int $windowSeconds, ?string $id = null): void
{
    rate_limit_ensure_schema();
    $bucket = mb_substr($action . ':' . ($id ?: (client_ip() ?: 'unknown')), 0, 140);
    $w = max(1, (int) $windowSeconds);
    try {
        $pdo = db();
        // Opportunistic cleanup of rows well past the window.
        $pdo->exec('DELETE FROM rate_limits WHERE created_at < (NOW() - INTERVAL ' . ($w * 4) . ' SECOND)');
        $c = $pdo->prepare('SELECT COUNT(*) FROM rate_limits WHERE bucket = ? AND created_at >= (NOW() - INTERVAL ' . $w . ' SECOND)');
        $c->execute([$bucket]);
        if ((int) $c->fetchColumn() >= max(1, $max)) {
            json(['error' => 'Too many requests. Please slow down and try again in a little while.'], 429);
        }
        $pdo->prepare('INSERT INTO rate_limits (bucket) VALUES (?)')->execute([$bucket]);
    } catch (Throwable $e) {
        if (app_debug()) error_log('rate_limit: ' . $e->getMessage());
        // fail open
    }
}

/* ---- Account lockout: too many WRONG passwords locks the account temporarily ---- */
const LOGIN_MAX_FAILS = 10;     // wrong-password attempts allowed…
const LOGIN_LOCK_SECONDS = 300; // …within / lock duration = 5 minutes.

/** The rate_limits bucket that tracks failed logins for one account. */
function login_fail_bucket(string $email): string
{
    return mb_substr('login_fail:' . strtolower(trim($email)), 0, 140);
}

/** Failed-login status for an account: recent fail count + seconds until unlock. */
function login_fail_status(string $email): array
{
    rate_limit_ensure_schema();
    try {
        $c = db()->prepare(
            'SELECT COUNT(*) AS c, TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()) AS age
             FROM rate_limits WHERE bucket = ? AND created_at >= (NOW() - INTERVAL ' . LOGIN_LOCK_SECONDS . ' SECOND)'
        );
        $c->execute([login_fail_bucket($email)]);
        $row = $c->fetch() ?: [];
        $count = (int) ($row['c'] ?? 0);
        $retry = max(0, LOGIN_LOCK_SECONDS - (int) ($row['age'] ?? 0));
        return ['count' => $count, 'retry_after' => $retry];
    } catch (Throwable $e) {
        if (app_debug()) error_log('login_fail_status: ' . $e->getMessage());
        return ['count' => 0, 'retry_after' => 0];
    }
}

/**
 * If the account is already locked (>= LOGIN_MAX_FAILS recent wrong passwords),
 * block sign-in with 429, a clear message, and a `retry_after` (seconds) so the
 * UI can show a live countdown. Only WRONG attempts count; success clears them.
 */
function login_lock_check(string $email): void
{
    $st = login_fail_status($email);
    if ($st['count'] >= LOGIN_MAX_FAILS) {
        json([
            'error'       => 'Too many incorrect password attempts. This account is locked for 5 minutes. Please wait for the timer to finish or reset your password.',
            'locked'      => true,
            'retry_after' => $st['retry_after'],
            'max'         => LOGIN_MAX_FAILS,
        ], 429);
    }
}

/** Record one failed login attempt for an account. */
function login_fail_record(string $email): void
{
    rate_limit_ensure_schema();
    try { db()->prepare('INSERT INTO rate_limits (bucket) VALUES (?)')->execute([login_fail_bucket($email)]); }
    catch (Throwable $e) { if (app_debug()) error_log('login_fail_record: ' . $e->getMessage()); }
}

/** Clear an account's failed-login history (called after a successful sign-in). */
function login_fail_clear(string $email): void
{
    try { db()->prepare('DELETE FROM rate_limits WHERE bucket = ?')->execute([login_fail_bucket($email)]); }
    catch (Throwable $e) { if (app_debug()) error_log('login_fail_clear: ' . $e->getMessage()); }
}

/**
 * Central password-policy check (audit INFO-1). Requires at least 8 characters
 * with a letter AND a number. Sends HTTP 422 and exits on failure. Call this at
 * every place a password is set or changed (register, reset, profile, change,
 * admin-created accounts) so the rule lives in one spot.
 */
function assert_password_strength(string $pass): void
{
    if (strlen($pass) < 8 || !preg_match('/[A-Za-z]/', $pass) || !preg_match('/\d/', $pass)) {
        json(['error' => 'Password must be at least 8 characters and include a letter and a number.'], 422);
    }
}

/** Whether email verification is enforced (default off preserves current behavior). */
function email_verification_required(): bool
{
    return filter_var(env('EMAIL_VERIFICATION_REQUIRED', 'false'), FILTER_VALIDATE_BOOLEAN);
}

/** Require a logged-in user (any role) or fail 401. */
function require_login(): array
{
    $u = current_user();
    if (!$u) {
        json(['error' => 'Authentication required.'], 401);
    }
    if (!in_array((string) ($u['role'] ?? ''), ['admin', 'super_admin', 'editor'], true)
        && (string) ($u['approval_status'] ?? 'pending') !== 'approved') {
        json(['error' => 'Your account is pending admin approval.'], 403);
    }
    return $u;
}

/** Require an admin-level user or fail 403. */
function require_admin(): array
{
    $u = require_login();
    if (!in_array($u['role'], ['admin', 'super_admin', 'editor'], true)) {
        json(['error' => 'Admin access required.'], 403);
    }
    return $u;
}

/** Require a judge (or admin, for testing) or fail 403. */
function require_judge(): array
{
    $u = require_login();
    if (!in_array($u['role'], ['judge', 'admin', 'super_admin'], true)) {
        json(['error' => 'Judge access required.'], 403);
    }
    return $u;
}

/**
 * Admin "view as user" impersonation. The active session is swapped to the
 * target user while the original admin id is parked in the session so it can
 * be restored. current_user() then resolves to the impersonated user, so every
 * existing dashboard/endpoint renders exactly as that user would see it.
 */
function impersonation_active(): bool
{
    return !empty($_SESSION['impersonator_uid']);
}

/** The original admin behind an active impersonation, if any. */
function impersonator_user(): ?array
{
    $id = (int) ($_SESSION['impersonator_uid'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    try {
        $stmt = db()->prepare('SELECT id, full_name, email, role FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Begin (or re-target) impersonation. Preserves the original admin id. */
function start_impersonation(int $adminId, int $targetId): void
{
    if (empty($_SESSION['impersonator_uid'])) {
        $_SESSION['impersonator_uid'] = $adminId;
    }
    $_SESSION['uid'] = $targetId;
}

/** Restore the original admin session. Returns false when not impersonating. */
function stop_impersonation(): bool
{
    if (empty($_SESSION['impersonator_uid'])) {
        return false;
    }
    $_SESSION['uid'] = (int) $_SESSION['impersonator_uid'];
    unset($_SESSION['impersonator_uid']);
    return true;
}

function admin_user_detail_payload(int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT u.id, u.full_name, u.email, u.role, u.email_verified_at, u.approval_status,
                u.approval_note, u.approval_reviewed_by_user_id, u.approval_reviewed_at,
                u.created_at, u.updated_at,
                rv.full_name AS approval_reviewed_by_name,
                rv.email AS approval_reviewed_by_email,
                rv.role AS approval_reviewed_by_role
         FROM users u
         LEFT JOIN users rv ON rv.id = u.approval_reviewed_by_user_id
         WHERE u.id = ?
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    if (!$user) {
        return null;
    }

    $field = static function (string $label, mixed $value): array {
        if ($value === null || $value === '') {
            $value = '—';
        } elseif (is_bool($value)) {
            $value = $value ? 'Yes' : 'No';
        } elseif (is_array($value)) {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return ['label' => $label, 'value' => $value];
    };

    $section = static function (string $title, array $fields): array {
        return ['title' => $title, 'fields' => array_values($fields)];
    };

    $sections = [];
    $tables = [];

    $sections[] = $section('Account', [
        $field('Full Name', $user['full_name']),
        $field('Email', $user['email']),
        $field('Role', $user['role']),
        $field('Email Verified', $user['email_verified_at'] ?? null),
        $field('Created At', $user['created_at']),
        $field('Updated At', $user['updated_at'] ?? null),
    ]);

    $sections[] = $section('Approval', [
        $field('Status', $user['approval_status'] ?? null),
        $field('Note', $user['approval_note'] ?? null),
        $field('Reviewed By', trim((string) ($user['approval_reviewed_by_name'] ?? '')) !== ''
            ? $user['approval_reviewed_by_name'] . (
                trim((string) ($user['approval_reviewed_by_email'] ?? '')) !== ''
                    ? ' (' . $user['approval_reviewed_by_email'] . ')'
                    : ''
            )
            : null),
        $field('Reviewed Role', $user['approval_reviewed_by_role'] ?? null),
        $field('Reviewed At', $user['approval_reviewed_at'] ?? null),
    ]);

    $role = (string) ($user['role'] ?? '');

    if ($role === 'student') {
        $student = new_school_fetch_student_by_user_id($userId);
        if ($student) {
            $interviewCount = new_school_student_interview_count((int) $student['id']);
            $parent = new_school_fetch_parent_by_student_id((int) $student['id']);
            $school = !empty($student['school_id'])
                ? new_school_fetch_school_by_id((int) $student['school_id'])
                : new_school_fetch_school_by_name((string) ($student['school_name'] ?? ''));
            $teacher = !empty($student['teacher_id'])
                ? new_school_fetch_teacher_by_id((int) $student['teacher_id'])
                : null;
            $submission = new_school_fetch_submission_by_student_id((int) $student['id']);
            $winner = new_school_fetch_winner_by_student_id((int) $student['id']);

            $sections[] = $section('Student Registration', [
                $field('Participant ID', $student['participant_id']),
                $field('Username', $student['student_username']),
                $field('Age', $student['age']),
                $field('Date of Birth', $student['date_of_birth']),
                $field('Phone Number', $student['phone_number']),
                $field('Email', $student['email']),
                $field('Home Address', $student['home_address']),
                $field('School Name', $student['school_name']),
                $field('Grade Level', $student['grade_level']),
                $field('Parent Name', $student['parent_name']),
                $field('Parent Phone', $student['parent_phone']),
                $field('Parent Email', $student['parent_email']),
                $field('Parent Consent', $student['parent_consent_status']),
                $field('School Approval', $student['school_approval_status']),
                $field('Teacher Approval', $student['teacher_approval_status']),
                $field('Submission Status', $student['submission_status']),
                $field('Overall Status', $student['overall_status']),
            ]);

            if ($parent) {
                $sections[] = $section('Parent Details', [
                    $field('Parent Full Name', $parent['parent_full_name']),
                    $field('Relationship', $parent['relationship_to_student']),
                    $field('Phone Number', $parent['phone_number']),
                    $field('Email', $parent['email']),
                    $field('Home Address', $parent['home_address']),
                    $field('Consented At', $parent['consented_at'] ?? null),
                    $field('Approved At', $parent['approved_at'] ?? null),
                ]);
            }

            if ($school) {
                $sections[] = $section('School Link', [
                    $field('School Name', $school['school_name']),
                    $field('District', $school['school_district']),
                    $field('Main Phone', $school['main_phone']),
                    $field('Principal', $school['principal_name']),
                    $field('Administrator', $school['administrator_name']),
                    $field('Administrator Email', $school['administrator_email']),
                    $field('Administrator Phone', $school['administrator_phone']),
                    $field('Status', $school['status']),
                ]);
            }

            if ($teacher) {
                $sections[] = $section('Teacher Link', [
                    $field('Teacher Name', $teacher['teacher_full_name']),
                    $field('School Email', $teacher['school_email']),
                    $field('Phone Number', $teacher['phone_number']),
                    $field('Department', $teacher['role_department']),
                    $field('Grade Level Supported', $teacher['grade_level_supported']),
                    $field('Linked School', $teacher['linked_school_name'] ?? null),
                    $field('Status', $teacher['status']),
                ]);
            }

            $sections[] = $section('Progress', [
                $field('Interview Count', $interviewCount),
                $field('Submission Ready', !new_school_submission_is_locked($student, $interviewCount)),
                $field('Winner', $winner ? $winner['place'] . ' place' : '—'),
            ]);

            if ($submission) {
                $sections[] = $section('Submission', [
                    $field('Status', $submission['status']),
                    $field('Problem Identified', $submission['problem_identified']),
                    $field('Why It Matters', $submission['why_it_matters']),
                    $field('Proposed Solution', $submission['proposed_solution']),
                    $field('How It Helps', $submission['how_it_helps']),
                    $field('Expected Impact', $submission['expected_impact']),
                    $field('Video URL', $submission['video_url'] ?? null),
                    $field('Written URL', $submission['written_url'] ?? null),
                    $field('Reviewed By', $submission['reviewer_name'] ?? null),
                    $field('Reviewed At', $submission['reviewed_at'] ?? null),
                ]);
            }

            $interviews = array_map(
                static fn(array $row): array => [
                    'visit_number' => (int) ($row['visit_number'] ?? 0),
                    'business_name' => (string) ($row['business_name'] ?? ''),
                    'owner_name' => (string) ($row['owner_name'] ?? ''),
                    'business_category' => (string) ($row['business_category'] ?? ''),
                    'date_of_visit' => (string) ($row['date_of_visit'] ?? ''),
                    'main_challenge' => (string) ($row['main_challenge'] ?? ''),
                ],
                array_slice(new_school_fetch_student_interviews((int) $student['id']), 0, 10)
            );
            if ($interviews !== []) {
                $tables[] = [
                    'title' => 'Business Interviews',
                    'columns' => ['Visit', 'Business', 'Owner', 'Category', 'Date', 'Challenge'],
                    'rows' => $interviews,
                ];
            }

            $approvals = new_school_fetch_student_approvals((int) $student['id']);
            $approvalRows = array_values(array_filter([
                $approvals['school'] ? [
                    'approval_type' => 'School',
                    'status' => (string) ($approvals['school']['status'] ?? ''),
                    'reviewer_name' => (string) ($approvals['school']['reviewer_name'] ?? ''),
                    'reviewer_role' => (string) ($approvals['school']['reviewer_role'] ?? ''),
                    'approved_at' => (string) ($approvals['school']['approved_at'] ?? ''),
                    'notes' => (string) ($approvals['school']['notes'] ?? ''),
                ] : null,
                $approvals['teacher'] ? [
                    'approval_type' => 'Teacher',
                    'status' => (string) ($approvals['teacher']['status'] ?? ''),
                    'reviewer_name' => (string) ($approvals['teacher']['reviewer_name'] ?? ''),
                    'reviewer_role' => (string) ($approvals['teacher']['reviewer_role'] ?? ''),
                    'approved_at' => (string) ($approvals['teacher']['approved_at'] ?? ''),
                    'notes' => (string) ($approvals['teacher']['notes'] ?? ''),
                ] : null,
            ]));
            if ($approvalRows !== []) {
                $tables[] = [
                    'title' => 'School / Teacher Approvals',
                    'columns' => ['Type', 'Status', 'Reviewer', 'Role', 'Approved At', 'Notes'],
                    'rows' => $approvalRows,
                ];
            }
        }
    } elseif ($role === 'parent') {
        $parent = new_school_fetch_parent_by_user_id($userId);
        if ($parent) {
            $student = new_school_fetch_student_by_id((int) $parent['student_id']);
            $sections[] = $section('Parent Registration', [
                $field('Parent Full Name', $parent['parent_full_name']),
                $field('Relationship', $parent['relationship_to_student']),
                $field('Phone Number', $parent['phone_number']),
                $field('Email', $parent['email']),
                $field('Home Address', $parent['home_address']),
                $field('Consented At', $parent['consented_at'] ?? null),
                $field('Approved At', $parent['approved_at'] ?? null),
            ]);
            if ($student) {
                $sections[] = $section('Linked Student', [
                    $field('Student Name', $student['full_name']),
                    $field('Participant ID', $student['participant_id']),
                    $field('School Name', $student['school_name']),
                    $field('Grade Level', $student['grade_level']),
                    $field('Parent Consent', $student['parent_consent_status']),
                    $field('School Approval', $student['school_approval_status']),
                    $field('Teacher Approval', $student['teacher_approval_status']),
                    $field('Submission Status', $student['submission_status']),
                    $field('Overall Status', $student['overall_status']),
                ]);
                $sections[] = $section('Progress', [
                    $field('Interview Count', new_school_student_interview_count((int) $student['id'])),
                    $field('Submission Ready', !new_school_submission_is_locked($student, new_school_student_interview_count((int) $student['id']))),
                ]);
            }
        }
    } elseif ($role === 'school') {
        $school = new_school_fetch_school_by_user_id($userId);
        if ($school) {
            $sections[] = $section('School Registration', [
                $field('School Name', $school['school_name']),
                $field('School Address', $school['school_address']),
                $field('School District', $school['school_district']),
                $field('Main Phone', $school['main_phone']),
                $field('Principal Name', $school['principal_name']),
                $field('Administrator Name', $school['administrator_name']),
                $field('Administrator Email', $school['administrator_email']),
                $field('Administrator Phone', $school['administrator_phone']),
                $field('Status', $school['status']),
            ]);

            $assignedStudents = array_map(
                static fn(array $row): array => [
                    'name' => (string) ($row['full_name'] ?? ''),
                    'grade_level' => (string) ($row['grade_level'] ?? ''),
                    'overall_status' => (string) ($row['overall_status'] ?? ''),
                    'parent_consent_status' => (string) ($row['parent_consent_status'] ?? ''),
                    'school_approval_status' => (string) ($row['school_approval_status'] ?? ''),
                    'teacher_approval_status' => (string) ($row['teacher_approval_status'] ?? ''),
                    'submission_status' => (string) ($row['submission_status'] ?? ''),
                ],
                array_slice(new_school_fetch_students_for_school($school), 0, 12)
            );
            if ($assignedStudents !== []) {
                $tables[] = [
                    'title' => 'Assigned Students',
                    'columns' => ['Name', 'Grade', 'Overall Status', 'Parent', 'School', 'Teacher', 'Submission'],
                    'rows' => $assignedStudents,
                ];
            }
        }
    } elseif ($role === 'teacher') {
        $teacher = new_school_fetch_teacher_by_user_id($userId);
        if ($teacher) {
            $sections[] = $section('Teacher Registration', [
                $field('Teacher Name', $teacher['teacher_full_name']),
                $field('School Email', $teacher['school_email']),
                $field('Phone Number', $teacher['phone_number']),
                $field('Department', $teacher['role_department']),
                $field('Grade Level Supported', $teacher['grade_level_supported']),
                $field('Linked School', $teacher['linked_school_name'] ?? null),
                $field('Status', $teacher['status']),
            ]);

            $assignedStudents = array_map(
                static fn(array $row): array => [
                    'name' => (string) ($row['full_name'] ?? ''),
                    'grade_level' => (string) ($row['grade_level'] ?? ''),
                    'overall_status' => (string) ($row['overall_status'] ?? ''),
                    'parent_consent_status' => (string) ($row['parent_consent_status'] ?? ''),
                    'school_approval_status' => (string) ($row['school_approval_status'] ?? ''),
                    'teacher_approval_status' => (string) ($row['teacher_approval_status'] ?? ''),
                    'submission_status' => (string) ($row['submission_status'] ?? ''),
                ],
                array_slice(new_school_fetch_students_for_teacher($teacher), 0, 12)
            );
            if ($assignedStudents !== []) {
                $tables[] = [
                    'title' => 'Assigned Students',
                    'columns' => ['Name', 'Grade', 'Overall Status', 'Parent', 'School', 'Teacher', 'Submission'],
                    'rows' => $assignedStudents,
                ];
            }
        }
    }

    return [
        'user' => $user,
        'sections' => $sections,
        'tables' => $tables,
    ];
}

function csrf_token(): string
{
    return (string) ($_SESSION['csrf_token'] ?? '');
}

function require_csrf(): void
{
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    // First-party page-view telemetry is a fire-and-forget beacon (fires on every
    // route change, sometimes before the CSRF token is bootstrapped). It records
    // nothing of consequence and already swallows its own errors — exempt it from
    // CSRF so it never 500s a normal page load.
    $route = trim((string) ($_GET['r'] ?? ''), '/');
    if ($route === 'analytics/track') {
        return;
    }

    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if ($token === '' || !hash_equals(csrf_token(), $token)) {
        // 403 (not 419): Apache rewrites the non-standard 419 status to 500, which
        // defeats the client's CSRF-refresh retry. The `csrf` marker lets the client
        // recognise this as a token failure and re-bootstrap + retry.
        json(['error' => 'Invalid CSRF token.', 'csrf' => true], 403);
    }
}

/* ---- Website traffic tracking (first-party page views) ---- */
function site_visits_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    db()->exec(
        "CREATE TABLE IF NOT EXISTS site_visits (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            visitor_token VARCHAR(64) NOT NULL,
            user_id INT DEFAULT NULL,
            path VARCHAR(512) NOT NULL,
            referrer VARCHAR(512) DEFAULT NULL,
            user_agent VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_visits_created (created_at),
            INDEX idx_visits_visitor (visitor_token),
            INDEX idx_visits_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    // Self-heal: add user_id to older installs that predate the logged-in linkage.
    try {
        $has = (int) db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_visits' AND COLUMN_NAME = 'user_id'")->fetchColumn();
        if ($has === 0) {
            db()->exec("ALTER TABLE site_visits ADD COLUMN user_id INT DEFAULT NULL, ADD INDEX idx_visits_user (user_id)");
        }
    } catch (\Throwable $e) { /* best-effort */ }
    $ready = true;
}

/* ---------- Community media gallery (public + admin) ---------- */

/** Self-healing schema for the community gallery submission + file tables. */
function gallery_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS gallery_submissions (
            id             INT AUTO_INCREMENT PRIMARY KEY,
            user_id        INT DEFAULT NULL,
            submitter_name VARCHAR(160) NOT NULL,
            submitter_email VARCHAR(160) NOT NULL,
            organization   VARCHAR(180) DEFAULT NULL,
            message        TEXT DEFAULT NULL,
            overall_status ENUM('pending_review','partially_approved','approved','rejected') NOT NULL DEFAULT 'pending_review',
            created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_gallery_submissions_status (overall_status, created_at),
            INDEX idx_gallery_submissions_user (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS gallery_submission_files (
            id               INT AUTO_INCREMENT PRIMARY KEY,
            submission_id    INT NOT NULL,
            original_name    VARCHAR(255) NOT NULL,
            display_title    VARCHAR(180) NOT NULL,
            file_url         VARCHAR(255) NOT NULL,
            mime_type        VARCHAR(120) NOT NULL,
            media_kind       ENUM('image','video') NOT NULL,
            size_bytes       BIGINT NOT NULL DEFAULT 0,
            approval_status  ENUM('pending_review','approved','rejected') NOT NULL DEFAULT 'pending_review',
            reviewed_by_user_id INT DEFAULT NULL,
            reviewed_by_name VARCHAR(160) DEFAULT NULL,
            reviewed_at      TIMESTAMP NULL DEFAULT NULL,
            approved_at      TIMESTAMP NULL DEFAULT NULL,
            rejected_at      TIMESTAMP NULL DEFAULT NULL,
            created_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at       TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_gallery_files_submission (submission_id, created_at),
            INDEX idx_gallery_files_status (approval_status, media_kind, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

/** Build one admin gallery row: the submission fields + its already-formatted files. */
function gallery_admin_submission_row(array $s, array $files): array
{
    return [
        'id'              => (int) $s['id'],
        'user_id'         => isset($s['user_id']) && $s['user_id'] !== null ? (int) $s['user_id'] : null,
        'submitter_name'  => (string) $s['submitter_name'],
        'submitter_email' => (string) $s['submitter_email'],
        'organization'    => ($s['organization'] ?? '') !== '' ? (string) $s['organization'] : null,
        'message'         => ($s['message'] ?? '') !== '' ? (string) $s['message'] : null,
        'overall_status'  => (string) $s['overall_status'],
        'created_at'      => $s['created_at'] ?? null,
        'updated_at'      => $s['updated_at'] ?? null,
        'files'           => $files,
    ];
}

/** Public gallery payload: approved image + video files with contributor credit. */
function gallery_public_payload(): array
{
    gallery_ensure_schema();
    $rows = db()->query(
        'SELECT f.id, f.submission_id, f.display_title, f.original_name, f.file_url, f.mime_type,
                f.media_kind, f.size_bytes, s.submitter_name AS credit_name, s.organization AS credit_organization,
                s.created_at AS submitted_at, f.approved_at
         FROM gallery_submission_files f
         JOIN gallery_submissions s ON s.id = f.submission_id
         WHERE f.approval_status = "approved"
         ORDER BY f.approved_at DESC, f.id DESC'
    )->fetchAll() ?: [];
    $items = array_map(static fn(array $r): array => [
        'id'                  => (int) $r['id'],
        'submission_id'       => (int) $r['submission_id'],
        'display_title'       => (string) $r['display_title'],
        'original_name'       => (string) $r['original_name'],
        'file_url'            => (string) $r['file_url'],
        'mime_type'           => (string) $r['mime_type'],
        'media_kind'          => (string) $r['media_kind'],
        'size_bytes'          => (int) $r['size_bytes'],
        'credit_name'         => (string) $r['credit_name'],
        'credit_organization' => ($r['credit_organization'] ?? '') !== '' ? (string) $r['credit_organization'] : null,
        'submitted_at'        => $r['submitted_at'] ?? null,
        'approved_at'         => $r['approved_at'] ?? null,
    ], $rows);
    return ['items' => $items];
}

/** Allowed image MIME types for gallery uploads → file extension. */
function gallery_allowed_image_mimes(): array
{
    return ['image/jpeg' => 'jpg', 'image/pjpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
}

/** Allowed video MIME types for gallery uploads → file extension. */
function gallery_allowed_video_mimes(): array
{
    return ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov', 'video/x-matroska' => 'mkv'];
}

/**
 * Normalize the PHP $_FILES entry for a multi-file field (name="files[]") into a
 * flat list of per-file arrays {name,type,tmp_name,error,size}. Also tolerates a
 * single-file shape. Skips slots with no file selected.
 */
function gallery_normalize_uploads($files): array
{
    if (!is_array($files) || !isset($files['name'])) return [];
    $out = [];
    if (is_array($files['name'])) {
        $count = count($files['name']);
        for ($i = 0; $i < $count; $i++) {
            $err = (int) ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) continue; // empty slot
            $out[] = [
                'name'     => (string) ($files['name'][$i] ?? ''),
                'type'     => (string) ($files['type'][$i] ?? ''),
                'tmp_name' => (string) ($files['tmp_name'][$i] ?? ''),
                'error'    => $err,
                'size'     => (int) ($files['size'][$i] ?? 0),
            ];
        }
    } else {
        $err = (int) ($files['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_NO_FILE) {
            $out[] = [
                'name'     => (string) ($files['name'] ?? ''),
                'type'     => (string) ($files['type'] ?? ''),
                'tmp_name' => (string) ($files['tmp_name'] ?? ''),
                'error'    => $err,
                'size'     => (int) ($files['size'] ?? 0),
            ];
        }
    }
    return $out;
}

/** Human-readable message for a PHP upload error code. */
function gallery_upload_error_message(int $code): string
{
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'One of the files is too large.';
        case UPLOAD_ERR_PARTIAL:
            return 'A file was only partially uploaded. Please try again.';
        case UPLOAD_ERR_NO_FILE:
            return 'No file was uploaded.';
        case UPLOAD_ERR_NO_TMP_DIR:
        case UPLOAD_ERR_CANT_WRITE:
            return 'The server could not save the upload. Please try again.';
        case UPLOAD_ERR_EXTENSION:
            return 'The upload was blocked by the server.';
        default:
            return 'The file could not be uploaded. Please try again.';
    }
}

/** Turn an original filename into a friendly display title (no extension). */
function gallery_title_from_filename(string $name): string
{
    $base = pathinfo($name, PATHINFO_FILENAME);
    $base = preg_replace('/[_\-]+/', ' ', $base);
    $base = trim(preg_replace('/\s+/', ' ', (string) $base));
    if ($base === '') return 'Untitled';
    // Title-case gently, keep it within the column limit.
    return mb_substr(function_exists('mb_convert_case') ? mb_convert_case($base, MB_CASE_TITLE, 'UTF-8') : ucwords($base), 0, 180);
}

/**
 * Recompute a gallery submission's overall_status from its files' statuses and
 * persist it. Returns the new overall status.
 *   all approved  → approved
 *   all rejected  → rejected
 *   any approved (mixed) → partially_approved
 *   otherwise     → pending_review
 */
function gallery_recompute_submission_status(int $submissionId): string
{
    gallery_ensure_schema();
    $stmt = db()->prepare(
        "SELECT
            COUNT(*) AS total,
            SUM(approval_status = 'approved') AS approved,
            SUM(approval_status = 'rejected') AS rejected
         FROM gallery_submission_files WHERE submission_id = ?"
    );
    $stmt->execute([$submissionId]);
    $r = $stmt->fetch() ?: ['total' => 0, 'approved' => 0, 'rejected' => 0];
    $total = (int) $r['total'];
    $approved = (int) $r['approved'];
    $rejected = (int) $r['rejected'];

    if ($total === 0) {
        $overall = 'pending_review';
    } elseif ($approved === $total) {
        $overall = 'approved';
    } elseif ($rejected === $total) {
        $overall = 'rejected';
    } elseif ($approved > 0) {
        $overall = 'partially_approved';
    } else {
        $overall = 'pending_review';
    }
    db()->prepare('UPDATE gallery_submissions SET overall_status = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$overall, $submissionId]);
    return $overall;
}

/** A single user's own gallery submissions (newest first) with their files — for the "my uploads" view. */
function gallery_user_submissions(int $userId): array
{
    gallery_ensure_schema();
    $subs = db()->prepare('SELECT * FROM gallery_submissions WHERE user_id = ? ORDER BY created_at DESC, id DESC');
    $subs->execute([$userId]);
    $rows = $subs->fetchAll() ?: [];
    if ($rows === []) return [];
    $ids = array_map(static fn(array $s): int => (int) $s['id'], $rows);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $fstmt = db()->prepare(
        "SELECT id, submission_id, original_name, display_title, file_url, mime_type, media_kind, size_bytes,
                approval_status, reviewed_at, approved_at, rejected_at, created_at
         FROM gallery_submission_files WHERE submission_id IN ($in) ORDER BY created_at ASC, id ASC"
    );
    $fstmt->execute($ids);
    $bySub = [];
    foreach ($fstmt->fetchAll() ?: [] as $f) {
        $bySub[(int) $f['submission_id']][] = [
            'id'              => (int) $f['id'],
            'submission_id'   => (int) $f['submission_id'],
            'original_name'   => (string) $f['original_name'],
            'display_title'   => (string) $f['display_title'],
            'file_url'        => (string) $f['file_url'],
            'mime_type'       => (string) $f['mime_type'],
            'media_kind'      => (string) $f['media_kind'],
            'size_bytes'      => (int) $f['size_bytes'],
            'approval_status' => (string) $f['approval_status'],
            'reviewed_at'     => $f['reviewed_at'] ?? null,
            'approved_at'     => $f['approved_at'] ?? null,
            'rejected_at'     => $f['rejected_at'] ?? null,
            'created_at'      => $f['created_at'] ?? null,
        ];
    }
    return array_map(static fn(array $s): array => gallery_admin_submission_row($s, $bySub[(int) $s['id']] ?? []), $rows);
}

/** Record one page view. Best-effort: callers swallow errors so tracking never breaks a page. */
/** Analytics must never hold a secret: drop the query string and fragment (reset tokens,
 *  ?student=...) and mask the parent-consent QR token in /new-school/parent/<token>. */
function analytics_redact_url(string $url): string
{
    $url = trim($url);
    $url = preg_split('/[?#]/', $url, 2)[0] ?? '';
    return preg_replace('#(/new-school/parent/)[A-Za-z0-9]+#i', '$1:token', $url) ?? '';
}

function site_visits_record(string $path, string $visitorToken, ?string $referrer, ?string $userAgent, ?int $userId = null): void
{
    $path = analytics_redact_url($path);
    if ($referrer !== null && $referrer !== '') $referrer = analytics_redact_url($referrer);
    $visitorToken = trim($visitorToken);
    if ($path === '' || $visitorToken === '') {
        return;
    }
    site_visits_ensure_schema();
    $stmt = db()->prepare('INSERT INTO site_visits (visitor_token, user_id, path, referrer, user_agent) VALUES (?, ?, ?, ?, ?)');
    $stmt->execute([
        substr($visitorToken, 0, 64),
        $userId ?: null,
        substr($path, 0, 512),
        ($referrer !== null && $referrer !== '') ? substr($referrer, 0, 512) : null,
        ($userAgent !== null && $userAgent !== '') ? substr($userAgent, 0, 255) : null,
    ]);
}

function login_user(array $user): array
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $user['id'];
    // Record the account's session_version so a later password reset/change can
    // invalidate this session (see current_user).
    ensure_session_version_column();
    $_SESSION['sv'] = (int) ($user['session_version'] ?? 0);
    unset(
        $user['password_hash'],
        $user['email_verification_otp_hash'],
        $user['email_verification_otp_expires_at'],
        $user['email_verification_otp_sent_at'],
        $user['email_verification_otp_attempts']
    );
    return $user;
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

function storefront_inventory_defaults(): array
{
    $shipNow = 'Ships in 2-4 business days from the FC collection team.';
    $shipSoon = 'Preview item only. Fulfillment timing is announced at launch.';

    return [
        'hoodie-legacy' => [
            'name' => 'Founder Hoodie - Legacy Black',
            'category' => 'Hoodies',
            'tagline' => 'Heavyweight fleece built for statement days and everyday wear.',
            'description' => 'Heavyweight fleece hoodie with the embroidered FC emblem.',
            'details' => 'A premium hoodie designed to carry the Frantz Coutard signature look into daily rotation. It blends a clean front presentation with a substantial feel that fits the collection\'s purpose-driven identity.',
            'feature_list' => implode("\n", ['Heavyweight fleece body', 'Embroidered FC emblem', 'Relaxed everyday fit', 'Core collection staple']),
            'spec_list' => implode("\n", ['Category: Hoodie', 'Fit: Relaxed', 'Finish: Embroidered front logo', 'Collection: Core legacy line']),
            'shipping_note' => $shipNow,
            'image' => '/assets/merch-hoodie.webp',
            'price' => 68.0,
            'stock' => 24,
            'threshold' => 5,
            'restock_note' => 'Core collection stock',
            'visibility' => 'live',
            'sort_order' => 1,
        ],
        'tee-emblem' => [
            'name' => 'Premium Tee - FC Emblem',
            'category' => 'T-Shirts',
            'tagline' => 'A clean everyday tee with the FC emblem front and center.',
            'description' => 'Soft cotton tee with the FC emblem and an everyday fit.',
            'details' => 'This foundational tee keeps the collection simple, sharp, and wearable. It is built for repeat wear and anchors the merch line with a minimal brand-first statement.',
            'feature_list' => implode("\n", ['Soft cotton feel', 'Signature FC emblem', 'Everyday fit', 'Easy layering piece']),
            'spec_list' => implode("\n", ['Category: T-Shirt', 'Fit: Everyday standard', 'Style: Minimal front emblem', 'Collection: Core legacy line']),
            'shipping_note' => $shipNow,
            'image' => '/assets/merch-tee.webp',
            'price' => 34.0,
            'stock' => 48,
            'threshold' => 8,
            'restock_note' => 'Core collection stock',
            'visibility' => 'live',
            'sort_order' => 2,
        ],
        'cap-gold' => [
            'name' => 'Signature Cap - Gold FC',
            'category' => 'Caps',
            'tagline' => 'Structured cap with a gold monogram finish.',
            'description' => 'Structured cap with gold FC monogram and adjustable fit.',
            'details' => 'A crisp cap created for community events, travel, and everyday styling. The gold FC monogram gives the piece a more elevated look without losing versatility.',
            'feature_list' => implode("\n", ['Gold FC monogram', 'Structured crown', 'Adjustable fit', 'Easy everyday styling']),
            'spec_list' => implode("\n", ['Category: Cap', 'Fit: Adjustable', 'Style: Gold monogram front', 'Collection: Core legacy line']),
            'shipping_note' => $shipNow,
            'image' => '/assets/merch-cap.webp',
            'price' => 28.0,
            'stock' => 40,
            'threshold' => 6,
            'restock_note' => 'Core collection stock',
            'visibility' => 'live',
            'sort_order' => 3,
        ],
        'book-nts' => [
            'name' => 'From Nothing to Something - Hardcover',
            'category' => 'Books',
            'tagline' => 'A founder story built around resilience, purpose, and momentum.',
            'description' => 'Hardcover guide to the From Nothing to Something story.',
            'details' => 'A hardcover companion for readers who want the deeper founder narrative behind the ecosystem. It sits in the collection as both a story object and a conversation starter.',
            'feature_list' => implode("\n", ['Hardcover format', 'Founder story focus', 'Display-worthy edition', 'Gift-ready piece']),
            'spec_list' => implode("\n", ['Category: Book', 'Format: Hardcover', 'Theme: Founder journey', 'Collection: Reading line']),
            'shipping_note' => $shipNow,
            'image' => '/assets/brand-signature-white.webp',
            'price' => 24.0,
            'stock' => 64,
            'threshold' => 10,
            'restock_note' => 'Core collection stock',
            'visibility' => 'live',
            'sort_order' => 4,
        ],
        'pin-ltd' => [
            'name' => 'Limited Edition FC Lapel Pin',
            'category' => 'Collectibles',
            'tagline' => 'A small collectible piece for launch supporters and loyal buyers.',
            'description' => 'Gold enamel FC pin for collectors and launch supporters.',
            'details' => 'A collectible accessory designed for supporters who want a smaller-format piece from the collection. It works as a subtle brand signal across jackets, bags, and display setups.',
            'feature_list' => implode("\n", ['Gold enamel finish', 'Collector-friendly piece', 'Compact accessory format', 'Supporter favorite']),
            'spec_list' => implode("\n", ['Category: Collectible', 'Finish: Enamel', 'Use: Jacket, bag, display', 'Collection: Accessories line']),
            'shipping_note' => $shipNow,
            'image' => '/assets/merch-collectible.webp',
            'price' => 18.0,
            'stock' => 70,
            'threshold' => 10,
            'restock_note' => 'Core collection stock',
            'visibility' => 'live',
            'sort_order' => 5,
        ],
        'hoodie-c2l' => [
            'name' => 'From Community to Legacy Hoodie',
            'category' => 'Hoodies',
            'tagline' => 'A future drop built around the collection\'s legacy theme.',
            'description' => 'Premium brushed hoodie reserved for a future drop.',
            'details' => 'This upcoming hoodie is positioned as a premium follow-up piece for supporters who want the next visual chapter in the FC collection. It is visible now as a preview-only drop.',
            'feature_list' => implode("\n", ['Premium brushed finish', 'Legacy theme direction', 'Future public drop', 'Preview-only visibility']),
            'spec_list' => implode("\n", ['Category: Hoodie', 'Status: Upcoming', 'Collection: Future drop', 'Visibility: Preview only']),
            'shipping_note' => $shipSoon,
            'image' => '/assets/merch-hoodie.webp',
            'price' => 72.0,
            'stock' => 18,
            'threshold' => 4,
            'restock_note' => 'Upcoming drop',
            'visibility' => 'upcoming',
            'sort_order' => 6,
        ],
        'tee-tech' => [
            'name' => 'Technology For Good Tee',
            'category' => 'T-Shirts',
            'tagline' => 'A mission-first tee previewing the tech-for-good line.',
            'description' => 'A future tee drop centered on the tech-for-good mission.',
            'details' => 'An upcoming release dedicated to the platform\'s technology-for-good message. It is designed as a public preview item until the main release window opens.',
            'feature_list' => implode("\n", ['Mission-led messaging', 'Future tee release', 'Public preview status', 'Collection expansion piece']),
            'spec_list' => implode("\n", ['Category: T-Shirt', 'Status: Upcoming', 'Theme: Technology for good', 'Visibility: Preview only']),
            'shipping_note' => $shipSoon,
            'image' => '/assets/merch-tee.webp',
            'price' => 32.0,
            'stock' => 44,
            'threshold' => 8,
            'restock_note' => 'Upcoming drop',
            'visibility' => 'upcoming',
            'sort_order' => 7,
        ],
        'tee-vision' => [
            'name' => 'Visionary Tee',
            'category' => 'T-Shirts',
            'tagline' => 'A statement piece reserved for a later release window.',
            'description' => 'Statement tee reserved for a later release window.',
            'details' => 'A future statement tee for supporters who prefer a louder visual from the collection. It remains visible as a preview so the line can feel more complete before launch.',
            'feature_list' => implode("\n", ['Statement-forward graphic direction', 'Future release item', 'Preview-only storefront', 'Built for the next drop window']),
            'spec_list' => implode("\n", ['Category: T-Shirt', 'Status: Upcoming', 'Style: Statement piece', 'Visibility: Preview only']),
            'shipping_note' => $shipSoon,
            'image' => '/assets/merch-tee.webp',
            'price' => 30.0,
            'stock' => 36,
            'threshold' => 6,
            'restock_note' => 'Upcoming drop',
            'visibility' => 'upcoming',
            'sort_order' => 8,
        ],
        'cap-builder' => [
            'name' => 'Community Builder Cap',
            'category' => 'Caps',
            'tagline' => 'A future community release built around clean cap styling.',
            'description' => 'Structured cap saved for a future community release.',
            'details' => 'An upcoming cap that extends the accessories line with a community-focused angle. It is staged as a preview product until the release date is locked.',
            'feature_list' => implode("\n", ['Structured cap profile', 'Community-focused drop', 'Future release item', 'Preview-only availability']),
            'spec_list' => implode("\n", ['Category: Cap', 'Status: Upcoming', 'Collection: Accessories expansion', 'Visibility: Preview only']),
            'shipping_note' => $shipSoon,
            'image' => '/assets/merch-cap.webp',
            'price' => 26.0,
            'stock' => 32,
            'threshold' => 5,
            'restock_note' => 'Upcoming drop',
            'visibility' => 'upcoming',
            'sort_order' => 9,
        ],
        'book-blueprint' => [
            'name' => 'The Legacy Blueprint - eBook',
            'category' => 'Books',
            'tagline' => 'A future digital guide for readers who want the playbook.',
            'description' => 'Digital companion guide for a future resource release.',
            'details' => 'A digital companion resource previewed in the storefront for future launch planning. It is intended for buyers who want a more practical founder-framework resource.',
            'feature_list' => implode("\n", ['Digital-first format', 'Founder playbook direction', 'Future release resource', 'Preview-only visibility']),
            'spec_list' => implode("\n", ['Category: Book', 'Format: eBook', 'Status: Upcoming', 'Visibility: Preview only']),
            'shipping_note' => 'Digital delivery instructions will be shared at launch.',
            'image' => '/assets/brand-signature-white.webp',
            'price' => 14.0,
            'stock' => 96,
            'threshold' => 12,
            'restock_note' => 'Upcoming drop',
            'visibility' => 'upcoming',
            'sort_order' => 10,
        ],
        'print-signed' => [
            'name' => 'Signed Founder\'s Print',
            'category' => 'Art Prints',
            'tagline' => 'A premium collector print reserved for a later release.',
            'description' => 'Signed founder print reserved for a premium future drop.',
            'details' => 'A premium art-print style collectible created for supporters who want a display-focused piece from the brand. It stays preview-only until the signed release is scheduled.',
            'feature_list' => implode("\n", ['Signed print concept', 'Collector-focused release', 'Premium future drop', 'Display-ready item']),
            'spec_list' => implode("\n", ['Category: Art Print', 'Status: Upcoming', 'Collection: Premium drop', 'Visibility: Preview only']),
            'shipping_note' => $shipSoon,
            'image' => '/assets/brand-signature-white.webp',
            'price' => 48.0,
            'stock' => 16,
            'threshold' => 4,
            'restock_note' => 'Upcoming drop',
            'visibility' => 'upcoming',
            'sort_order' => 11,
        ],
    ];
}

function storefront_inventory_has_column(string $column): bool
{
    static $cache = [];
    if (array_key_exists($column, $cache)) {
        return $cache[$column];
    }

    try {
        $stmt = db()->prepare(
            'SELECT COUNT(*)
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
               AND COLUMN_NAME = ?'
        );
        $stmt->execute(['store_inventory', $column]);
        $cache[$column] = (int) $stmt->fetchColumn() > 0;
    } catch (Throwable $e) {
        $cache[$column] = false;
    }

    return $cache[$column];
}

function storefront_ensure_inventory_catalog_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }

    db()->exec(
        "CREATE TABLE IF NOT EXISTS store_inventory (
            product_id VARCHAR(40) PRIMARY KEY,
            name VARCHAR(160) DEFAULT NULL,
            category VARCHAR(80) DEFAULT NULL,
            tagline VARCHAR(180) DEFAULT NULL,
            description TEXT DEFAULT NULL,
            details TEXT DEFAULT NULL,
            feature_list TEXT DEFAULT NULL,
            spec_list TEXT DEFAULT NULL,
            shipping_note VARCHAR(180) DEFAULT NULL,
            image VARCHAR(255) DEFAULT NULL,
            price DECIMAL(10,2) DEFAULT NULL,
            stock INT NOT NULL DEFAULT 0,
            low_stock_threshold INT NOT NULL DEFAULT 5,
            restock_note VARCHAR(180) DEFAULT NULL,
            visibility ENUM('live','upcoming','hidden') NOT NULL DEFAULT 'live',
            sort_order INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS store_inventory_state (
            state_key VARCHAR(64) PRIMARY KEY,
            state_value VARCHAR(255) DEFAULT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $columns = [
        'name' => "ALTER TABLE store_inventory ADD COLUMN name VARCHAR(160) DEFAULT NULL AFTER product_id",
        'category' => "ALTER TABLE store_inventory ADD COLUMN category VARCHAR(80) DEFAULT NULL AFTER name",
        'tagline' => "ALTER TABLE store_inventory ADD COLUMN tagline VARCHAR(180) DEFAULT NULL AFTER category",
        'description' => "ALTER TABLE store_inventory ADD COLUMN description TEXT DEFAULT NULL AFTER tagline",
        'details' => "ALTER TABLE store_inventory ADD COLUMN details TEXT DEFAULT NULL AFTER description",
        'feature_list' => "ALTER TABLE store_inventory ADD COLUMN feature_list TEXT DEFAULT NULL AFTER details",
        'spec_list' => "ALTER TABLE store_inventory ADD COLUMN spec_list TEXT DEFAULT NULL AFTER feature_list",
        'shipping_note' => "ALTER TABLE store_inventory ADD COLUMN shipping_note VARCHAR(180) DEFAULT NULL AFTER spec_list",
        'image' => "ALTER TABLE store_inventory ADD COLUMN image VARCHAR(255) DEFAULT NULL AFTER shipping_note",
        'price' => "ALTER TABLE store_inventory ADD COLUMN price DECIMAL(10,2) DEFAULT NULL AFTER image",
        'visibility' => "ALTER TABLE store_inventory ADD COLUMN visibility ENUM('live','upcoming','hidden') NOT NULL DEFAULT 'live' AFTER restock_note",
        'sort_order' => "ALTER TABLE store_inventory ADD COLUMN sort_order INT NOT NULL DEFAULT 0 AFTER visibility",
    ];

    foreach ($columns as $column => $sql) {
        if (!storefront_inventory_has_column($column)) {
            db()->exec($sql);
        }
    }

    $ready = true;
}

function storefront_inventory_has_catalog_columns(): bool
{
    storefront_ensure_inventory_catalog_schema();
    return storefront_inventory_has_column('visibility');
}

function storefront_inventory_seed_marker_exists(?PDO $pdo = null): bool
{
    $pdo ??= db();
    storefront_ensure_inventory_catalog_schema();
    $stmt = $pdo->prepare('SELECT 1 FROM store_inventory_state WHERE state_key = ? LIMIT 1');
    $stmt->execute(['defaults_seeded']);
    return (bool) $stmt->fetchColumn();
}

function storefront_mark_inventory_seeded(?PDO $pdo = null): void
{
    $pdo ??= db();
    storefront_ensure_inventory_catalog_schema();
    $stmt = $pdo->prepare(
        'INSERT INTO store_inventory_state (state_key, state_value)
         VALUES (?, ?)
         ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)'
    );
    $stmt->execute(['defaults_seeded', '1']);
}

function storefront_seed_inventory_defaults(?PDO $pdo = null): void
{
    $pdo ??= db();
    storefront_ensure_inventory_catalog_schema();
    if (storefront_inventory_seed_marker_exists($pdo)) {
        return;
    }

    $countStmt = $pdo->query('SELECT COUNT(*) FROM store_inventory');
    if ($countStmt && (int) $countStmt->fetchColumn() > 0) {
        storefront_mark_inventory_seeded($pdo);
        return;
    }

    $defaults = storefront_inventory_defaults();

    $seed = $pdo->prepare(
        'INSERT IGNORE INTO store_inventory
           (product_id, name, category, tagline, description, details, feature_list, spec_list, shipping_note, image, price, stock, low_stock_threshold, restock_note, visibility, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    foreach ($defaults as $productId => $cfg) {
        $seed->execute([
            $productId,
            $cfg['name'] ?? null,
            $cfg['category'] ?? null,
            $cfg['tagline'] ?? null,
            $cfg['description'] ?? null,
            $cfg['details'] ?? null,
            $cfg['feature_list'] ?? null,
            $cfg['spec_list'] ?? null,
            $cfg['shipping_note'] ?? null,
            $cfg['image'] ?? null,
            (float) ($cfg['price'] ?? 0),
            (int) ($cfg['stock'] ?? 0),
            (int) ($cfg['threshold'] ?? 5),
            $cfg['restock_note'] ?? null,
            $cfg['visibility'] ?? 'live',
            (int) ($cfg['sort_order'] ?? 0),
        ]);
    }

    storefront_mark_inventory_seeded($pdo);
}

function storefront_inventory_rows(bool $includeHidden = false): array
{
    storefront_seed_inventory_defaults();
    $defaults = storefront_inventory_defaults();
    $rows = [];

    $sql = 'SELECT product_id, name, category, tagline, description, details, feature_list, spec_list, shipping_note,
                   image, price, stock, low_stock_threshold, restock_note, visibility, sort_order, updated_at
            FROM store_inventory';
    if (!$includeHidden) {
        $sql .= ' WHERE visibility <> "hidden"';
    }
    $sql .= ' ORDER BY sort_order ASC, product_id ASC';

    foreach (db()->query($sql)->fetchAll() as $row) {
        $productId = (string) $row['product_id'];
        $meta = $defaults[$productId] ?? [];
        $name = trim((string) ($row['name'] ?? '')) !== '' ? (string) $row['name'] : (string) ($meta['name'] ?? $productId);
        $category = trim((string) ($row['category'] ?? '')) !== '' ? (string) $row['category'] : (string) ($meta['category'] ?? '');
        $tagline = trim((string) ($row['tagline'] ?? '')) !== '' ? (string) $row['tagline'] : ($meta['tagline'] ?? null);
        $description = trim((string) ($row['description'] ?? '')) !== '' ? (string) $row['description'] : ($meta['description'] ?? null);
        $details = trim((string) ($row['details'] ?? '')) !== '' ? (string) $row['details'] : ($meta['details'] ?? null);
        $featureList = trim((string) ($row['feature_list'] ?? '')) !== '' ? (string) $row['feature_list'] : ($meta['feature_list'] ?? null);
        $specList = trim((string) ($row['spec_list'] ?? '')) !== '' ? (string) $row['spec_list'] : ($meta['spec_list'] ?? null);
        $shippingNote = trim((string) ($row['shipping_note'] ?? '')) !== '' ? (string) $row['shipping_note'] : ($meta['shipping_note'] ?? null);
        $image = trim((string) ($row['image'] ?? '')) !== '' ? (string) $row['image'] : ($meta['image'] ?? null);
        $price = $row['price'] !== null && $row['price'] !== '' ? (float) $row['price'] : (float) ($meta['price'] ?? 0);
        $stock = (int) ($row['stock'] ?? 0);
        $threshold = (int) ($row['low_stock_threshold'] ?? ($meta['threshold'] ?? 5));
        $visibility = (string) ($row['visibility'] ?? ($meta['visibility'] ?? 'live'));
        $stockStatus = inventory_status_label($stock, $threshold);
        $rows[] = [
            'product_id' => $productId,
            'name' => $name,
            'category' => $category,
            'tagline' => $tagline,
            'description' => $description,
            'details' => $details,
            'feature_list' => $featureList,
            'spec_list' => $specList,
            'shipping_note' => $shippingNote,
            'image' => $image,
            'price' => round($price, 2),
            'stock' => $stock,
            'low_stock_threshold' => $threshold,
            'visibility' => $visibility,
            'stock_status' => $stockStatus,
            'status' => $stockStatus,
            'restock_note' => $row['restock_note'] !== null && $row['restock_note'] !== ''
                ? (string) $row['restock_note']
                : ($meta['restock_note'] ?? null),
            'sort_order' => (int) ($row['sort_order'] ?? ($meta['sort_order'] ?? 0)),
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    return $rows;
}

function storefront_catalog(bool $includeHidden = true): array
{
    $catalog = [];
    foreach (storefront_inventory_rows($includeHidden) as $row) {
        $catalog[(string) $row['product_id']] = $row;
    }
    return $catalog;
}

function storefront_orders_has_column(string $column): bool
{
    static $cache = [];
    if (array_key_exists($column, $cache)) {
        return $cache[$column];
    }

    try {
        $stmt = db()->prepare('SHOW COLUMNS FROM orders LIKE ?');
        $stmt->execute([$column]);
        $cache[$column] = (bool) $stmt->fetch();
    } catch (Throwable $e) {
        $cache[$column] = false;
    }

    return $cache[$column];
}

function storefront_ensure_orders_payment_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }

    $columns = [
        'payment_provider' => "ALTER TABLE orders ADD COLUMN payment_provider VARCHAR(40) DEFAULT NULL AFTER payment_method",
        'payment_status' => "ALTER TABLE orders ADD COLUMN payment_status ENUM('pending','paid','failed','refunded') NOT NULL DEFAULT 'pending' AFTER payment_provider",
        'payment_session_id' => "ALTER TABLE orders ADD COLUMN payment_session_id VARCHAR(120) DEFAULT NULL AFTER payment_status",
        'payment_intent_id' => "ALTER TABLE orders ADD COLUMN payment_intent_id VARCHAR(120) DEFAULT NULL AFTER payment_session_id",
        'payment_confirmed_at' => "ALTER TABLE orders ADD COLUMN payment_confirmed_at TIMESTAMP NULL DEFAULT NULL AFTER payment_intent_id",
        'payment_url' => "ALTER TABLE orders ADD COLUMN payment_url TEXT DEFAULT NULL AFTER payment_confirmed_at",
        'payment_error' => "ALTER TABLE orders ADD COLUMN payment_error TEXT DEFAULT NULL AFTER payment_url",
        // The confirm / mark-paid UPDATEs write updated_at; older orders tables lack it.
        'updated_at' => "ALTER TABLE orders ADD COLUMN updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at",
    ];

    foreach ($columns as $column => $sql) {
        if (!storefront_orders_has_column($column)) {
            db()->exec($sql);
        }
    }

    $ready = true;
}

function storefront_public_base_url(): string
{
    $configured = trim((string) (env('APP_URL', '') ?: (env('FRONTEND_URL', '') ?: '')));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }

    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '') {
        return rtrim($origin, '/');
    }

    $host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    return $scheme . '://' . $host;
}

function storefront_stripe_secret_key(): string
{
    return trim((string) env('STRIPE_SECRET_KEY', ''));
}

function storefront_stripe_enabled(): bool
{
    return storefront_stripe_secret_key() !== '';
}

function storefront_stripe_api_request(string $method, string $path, array $payload = []): array
{
    $secret = storefront_stripe_secret_key();
    if ($secret === '') {
        return [
            'ok' => false,
            'status' => 0,
            'data' => null,
            'error' => 'Stripe checkout is not configured.',
        ];
    }

    $body = $payload !== [] ? http_build_query($payload, '', '&', PHP_QUERY_RFC3986) : null;
    $headers = [
        'Authorization: Bearer ' . $secret,
        'Content-Type: application/x-www-form-urlencoded',
        'Accept: application/json',
    ];

    $response = mail_http_request('https://api.stripe.com' . $path, $method, $body, $headers);
    $decoded = json_decode($response['body'], true);

    return [
        'ok' => $response['ok'],
        'status' => $response['status'],
        'data' => is_array($decoded) ? $decoded : null,
        'error' => $response['error'] !== '' ? $response['error'] : ($response['body'] !== '' ? $response['body'] : 'Stripe request failed.'),
    ];
}

function storefront_stripe_checkout_session(array $items, array $order, array $catalog, array $customer): array
{
    $successUrl = storefront_public_base_url() . '/store?checkout=success&order=' . rawurlencode((string) $order['order_no']) . '&session_id={CHECKOUT_SESSION_ID}';
    $cancelUrl = storefront_public_base_url() . '/store?checkout=cancelled&order=' . rawurlencode((string) $order['order_no']);

    $payload = [
        'mode' => 'payment',
        'success_url' => $successUrl,
        'cancel_url' => $cancelUrl,
        'client_reference_id' => (string) $order['order_no'],
        'customer_email' => (string) $customer['email'],
        'billing_address_collection' => 'required',
        'shipping_address_collection[allowed_countries][0]' => 'US',
        'metadata[order_no]' => (string) $order['order_no'],
        'metadata[customer_name]' => (string) $customer['name'],
        'metadata[customer_email]' => (string) $customer['email'],
        'metadata[source]' => 'merchandise_store',
        'payment_method_types[0]' => 'card',
    ];

    foreach ($items as $index => $item) {
        $productId = (string) $item['id'];
        $qty = max(1, (int) ($item['qty'] ?? 1));
        $catalogItem = $catalog[$productId] ?? [];
        $itemName = trim((string) ($catalogItem['name'] ?? $productId));
        $itemDesc = trim((string) ($catalogItem['description'] ?? ''));
        $price = (float) ($catalogItem['price'] ?? 0);

        $payload["line_items[$index][quantity]"] = $qty;
        $payload["line_items[$index][price_data][currency]"] = storefront_currency();
        $payload["line_items[$index][price_data][unit_amount]"] = (int) round($price * 100);
        $payload["line_items[$index][price_data][product_data][name]"] = $itemName;
        if ($itemDesc !== '') {
            $payload["line_items[$index][price_data][product_data][description]"] = $itemDesc;
        }
        $payload["line_items[$index][price_data][product_data][metadata][product_id]"] = $productId;
    }

    $response = storefront_stripe_api_request('POST', '/v1/checkout/sessions', $payload);
    if (!$response['ok'] || !is_array($response['data'])) {
        $message = is_string($response['error']) && $response['error'] !== '' ? $response['error'] : 'Stripe checkout could not be created.';
        if (is_array($response['data']) && isset($response['data']['error']['message'])) {
            $message = (string) $response['data']['error']['message'];
        }
        return ['ok' => false, 'error' => $message];
    }

    return [
        'ok' => true,
        'session' => $response['data'],
    ];
}

function storefront_stripe_checkout_session_detail(string $sessionId): array
{
    return storefront_stripe_api_request('GET', '/v1/checkout/sessions/' . rawurlencode($sessionId) . '?expand[]=payment_intent');
}

/* ==================== PayPal (Orders v2, approve+capture) ==================== */
function storefront_paypal_client_id(): string { return trim((string) env('PAYPAL_CLIENT_ID', '')); }
function storefront_paypal_secret(): string { return trim((string) env('PAYPAL_SECRET', '')); }
function storefront_paypal_enabled(): bool { return storefront_paypal_client_id() !== '' && storefront_paypal_secret() !== ''; }
function storefront_paypal_base(): string { return strtolower((string) env('PAYPAL_ENV', 'sandbox')) === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com'; }

function storefront_paypal_access_token(): array
{
    if (!storefront_paypal_enabled()) return ['ok' => false, 'error' => 'PayPal is not configured.'];
    $auth = base64_encode(storefront_paypal_client_id() . ':' . storefront_paypal_secret());
    $res = mail_http_request(storefront_paypal_base() . '/v1/oauth2/token', 'POST', 'grant_type=client_credentials', ['Authorization: Basic ' . $auth, 'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json']);
    $data = json_decode($res['body'], true);
    if (!$res['ok'] || empty($data['access_token'])) return ['ok' => false, 'error' => 'Could not authenticate with PayPal.'];
    return ['ok' => true, 'token' => (string) $data['access_token']];
}

/** Create a PayPal order; returns its id + the buyer approval redirect URL. */
function storefront_paypal_create_order(float $amount, string $currency, string $orderNo): array
{
    $tok = storefront_paypal_access_token();
    if (!$tok['ok']) return ['ok' => false, 'error' => $tok['error']];
    $return = storefront_public_base_url() . '/store?checkout=paypal&order=' . rawurlencode($orderNo);
    $cancel = storefront_public_base_url() . '/store?checkout=cancelled&order=' . rawurlencode($orderNo);
    $body = json_encode([
        'intent' => 'CAPTURE',
        'purchase_units' => [['reference_id' => $orderNo, 'custom_id' => $orderNo, 'amount' => ['currency_code' => strtoupper($currency), 'value' => number_format($amount, 2, '.', '')]]],
        'application_context' => ['brand_name' => 'Frantz Coutard Store', 'user_action' => 'PAY_NOW', 'return_url' => $return, 'cancel_url' => $cancel],
    ]);
    $res = mail_http_request(storefront_paypal_base() . '/v2/checkout/orders', 'POST', $body, ['Authorization: Bearer ' . $tok['token'], 'Content-Type: application/json', 'Accept: application/json']);
    $data = json_decode($res['body'], true);
    if (!$res['ok'] || empty($data['id'])) return ['ok' => false, 'error' => 'PayPal order could not be created.'];
    $approve = '';
    foreach (($data['links'] ?? []) as $l) { if (($l['rel'] ?? '') === 'approve') $approve = (string) $l['href']; }
    return ['ok' => true, 'id' => (string) $data['id'], 'approve_url' => $approve];
}

/** Capture an approved PayPal order. */
function storefront_paypal_capture_order(string $paypalOrderId): array
{
    $tok = storefront_paypal_access_token();
    if (!$tok['ok']) return ['ok' => false, 'error' => $tok['error']];
    $res = mail_http_request(storefront_paypal_base() . '/v2/checkout/orders/' . rawurlencode($paypalOrderId) . '/capture', 'POST', '{}', ['Authorization: Bearer ' . $tok['token'], 'Content-Type: application/json', 'Accept: application/json']);
    $data = json_decode($res['body'], true);
    if (!$res['ok'] || !is_array($data)) return ['ok' => false, 'error' => 'PayPal capture failed.'];
    return ['ok' => true, 'data' => $data, 'status' => (string) ($data['status'] ?? '')];
}

/* ==================== Payment provider registry ==================== */
function storefront_currency(): string { return strtolower((string) env('STORE_CURRENCY', 'usd')); }

/** Enabled providers, in display order. */
function storefront_payment_methods(): array
{
    $m = [];
    if (storefront_stripe_enabled()) $m[] = 'stripe';
    if (storefront_paypal_enabled()) $m[] = 'paypal';
    return $m;
}

/** Public payment config for the storefront (enabled methods + public keys). */
function storefront_payment_config(): array
{
    return [
        'methods' => storefront_payment_methods(),
        'currency' => storefront_currency(),
        'paypal_client_id' => storefront_paypal_enabled() ? storefront_paypal_client_id() : '',
    ];
}

/** Add the given order's line quantities back to inventory (used on release/cancel). */
function storefront_restock_order(PDO $pdo, array $order): void
{
    $items = json_decode((string) ($order['items'] ?? '[]'), true);
    if (!is_array($items)) return;
    $up = $pdo->prepare('UPDATE store_inventory SET stock = stock + ? WHERE product_id = ?');
    foreach ($items as $it) {
        $pid = (string) ($it['product_id'] ?? '');
        $qty = (int) ($it['qty'] ?? $it['quantity'] ?? 0);
        if ($pid !== '' && $qty > 0) $up->execute([$qty, $pid]);
    }
}

/**
 * Release stock reserved by orders that were never paid. Checkout decrements
 * stock up-front (a reservation); if the buyer abandons payment this returns the
 * stock after $maxAgeMinutes and marks the order cancelled — closing the
 * "anonymous checkout depletes stock forever" hole (M-3) without a cron.
 * Best-effort: swallows errors so it never blocks a real checkout.
 */
function storefront_release_expired_reservations(int $maxAgeMinutes = 30): void
{
    try {
        $pdo = db();
        $pdo->beginTransaction();
        $age = max(1, $maxAgeMinutes);
        $sel = $pdo->query(
            "SELECT id, items FROM orders
             WHERE payment_status = 'pending' AND status = 'pending'
               AND created_at < (NOW() - INTERVAL $age MINUTE)
             FOR UPDATE"
        );
        $stale = $sel->fetchAll();
        foreach ($stale as $order) {
            storefront_restock_order($pdo, $order);
            $pdo->prepare("UPDATE orders SET status = 'cancelled', payment_status = 'failed', updated_at = NOW() WHERE id = ?")
                ->execute([(int) $order['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        if (app_debug()) error_log('release_expired_reservations: ' . $e->getMessage());
    }
}

/**
 * Idempotently mark an order paid (used by stripe confirm + paypal-capture).
 *
 * When $verify is provided the payment is validated INSIDE the row lock before
 * the order is flipped to paid, closing the C-3/C-4 payment-binding holes:
 *   - expect_session : the provider order id the client presented MUST equal the
 *                      provider order id we stored for this order at checkout.
 *                      Stops replaying a genuine payment against a different
 *                      (more expensive) order_no.
 *   - amount_minor / currency : the amount actually captured MUST equal the
 *                      order total + store currency (blocks underpayment /
 *                      wrong-currency capture).
 *   - the provider payment/capture id must not already be attached to another
 *     order (blocks reusing one payment for two orders).
 */
function storefront_mark_order_paid(string $orderNo, string $provider, string $method, string $intentId, string $sessionId = '', ?array $verify = null): void
{
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lk = $pdo->prepare('SELECT payment_status, payment_session_id, total FROM orders WHERE order_no = ? LIMIT 1 FOR UPDATE');
        $lk->execute([$orderNo]);
        $row = $lk->fetch();
        if (!$row) { $pdo->rollBack(); json(['error' => 'Order not found.'], 404); }
        if ((string) $row['payment_status'] === 'paid') { $pdo->commit(); return; }

        if ($verify !== null) {
            // Bind the provider order id to THIS order.
            $expect = (string) ($verify['expect_session'] ?? '');
            $stored = (string) ($row['payment_session_id'] ?? '');
            if ($expect === '' || $stored === '' || !hash_equals($stored, $expect)) {
                $pdo->rollBack();
                json(['error' => 'Payment does not match this order.'], 400);
            }
            // Amount + currency must equal the order total (when the provider gives them).
            if (array_key_exists('amount_minor', $verify) && $verify['amount_minor'] !== null) {
                $orderMinor = (int) round(((float) $row['total']) * 100);
                if ((int) $verify['amount_minor'] !== $orderMinor) {
                    $pdo->rollBack();
                    json(['error' => 'Paid amount does not match the order total.'], 400);
                }
                $cur = strtoupper((string) ($verify['currency'] ?? ''));
                if ($cur !== '' && $cur !== strtoupper(storefront_currency())) {
                    $pdo->rollBack();
                    json(['error' => 'Payment currency does not match the order.'], 400);
                }
            }
            // One provider payment id may only ever settle a single order.
            if ($intentId !== '') {
                $dup = $pdo->prepare('SELECT COUNT(*) FROM orders WHERE payment_intent_id = ? AND order_no <> ?');
                $dup->execute([$intentId, $orderNo]);
                if ((int) $dup->fetchColumn() > 0) {
                    $pdo->rollBack();
                    json(['error' => 'This payment has already been used.'], 409);
                }
            }
        }

        $pdo->prepare(
            'UPDATE orders SET status = ?, payment_status = ?, payment_provider = ?, payment_method = ?,
                    payment_intent_id = ?, payment_session_id = COALESCE(NULLIF(?, ""), payment_session_id),
                    payment_confirmed_at = NOW(), updated_at = NOW()
             WHERE order_no = ?'
        )->execute(['paid', 'paid', $provider, $method, $intentId !== '' ? $intentId : null, $sessionId, $orderNo]);
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function inventory_status_label(int $stock, int $threshold): string
{
    if ($stock <= 0) {
        return 'out';
    }
    if ($stock <= $threshold) {
        return 'low';
    }
    return 'in';
}

function sponsor_organization_types(): array
{
    return [
        'Corporation',
        'Small Business',
        'Nonprofit',
        'Foundation',
        'College / University',
        'Healthcare Organization',
        'Financial Institution',
        'Government Agency',
        'Community Organization',
        'Other',
    ];
}

function sponsor_interest_options(): array
{
    return [
        'Attend Awards Ceremony',
        'Speaking Opportunity',
        'Student Mentorship Opportunities',
        'Scholarship Naming Opportunity',
        'School Grant Naming Opportunity',
        'Future Internship Opportunities',
        'Community Partnership Opportunities',
    ];
}

function sponsor_payment_status_options(): array
{
    return ['pending_check', 'check_received', 'payment_confirmed'];
}

function sponsor_approval_status_options(): array
{
    return ['pending_review', 'approved', 'rejected', 'published'];
}

function sponsor_payment_instruction_lines(): array
{
    return [
        'MAKE CHECK PAYABLE TO:',
        'TrendCatch Gives Back Inc.',
        '',
        'MAIL CHECK TO:',
        'Attention: FrantzCoutard.com',
        'Leave It Better Than You Found It',
        'Suite 1400',
        '118-35 Queens Blvd',
        'Forest Hills, NY 11375',
        '',
        'IMPORTANT:',
        'Please include your organization name, contact person, email address, and sponsorship level with your check.',
    ];
}

function sponsor_payment_instruction_text(): string
{
    return implode("\n", sponsor_payment_instruction_lines());
}

function sponsor_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }

    db()->exec(
        "CREATE TABLE IF NOT EXISTS sponsor_programs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(160) NOT NULL UNIQUE,
            name VARCHAR(220) NOT NULL,
            edition_name VARCHAR(220) DEFAULT NULL,
            headline VARCHAR(220) NOT NULL,
            subheadline TEXT NOT NULL,
            registration_opens DATE DEFAULT NULL,
            winners_announced DATE DEFAULT NULL,
            school_impact_grant_amount DECIMAL(12,2) NOT NULL DEFAULT 25000.00,
            student_scholarship_amount DECIMAL(12,2) NOT NULL DEFAULT 10000.00,
            educator_award_label VARCHAR(220) NOT NULL,
            age_range VARCHAR(40) NOT NULL DEFAULT '10-20',
            grade_range VARCHAR(40) NOT NULL DEFAULT 'Elementary–College',
            is_active TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_sponsor_programs_active (is_active, registration_opens, winners_announced)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS sponsorship_levels (
            id INT AUTO_INCREMENT PRIMARY KEY,
            program_id INT NOT NULL,
            slug VARCHAR(80) NOT NULL,
            name VARCHAR(120) NOT NULL,
            minimum_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_sponsorship_level (program_id, slug),
            CONSTRAINT fk_sponsorship_levels_program
                FOREIGN KEY (program_id) REFERENCES sponsor_programs(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    db()->exec(
        "CREATE TABLE IF NOT EXISTS sponsor_applications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            program_id INT NOT NULL,
            organization_name VARCHAR(180) NOT NULL,
            contact_person VARCHAR(160) NOT NULL,
            title_position VARCHAR(160) DEFAULT NULL,
            email_address VARCHAR(160) NOT NULL,
            phone_number VARCHAR(60) NOT NULL,
            website VARCHAR(255) DEFAULT NULL,
            street_address VARCHAR(255) NOT NULL,
            city VARCHAR(120) NOT NULL,
            state VARCHAR(120) NOT NULL,
            zip_code VARCHAR(30) NOT NULL,
            organization_type VARCHAR(120) NOT NULL,
            logo_url VARCHAR(255) DEFAULT NULL,
            company_bio TEXT NOT NULL,
            support_reason TEXT NOT NULL,
            sponsorship_level_slug VARCHAR(80) NOT NULL,
            sponsorship_level_name VARCHAR(120) NOT NULL,
            sponsorship_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            custom_amount TINYINT(1) NOT NULL DEFAULT 0,
            interests_json LONGTEXT DEFAULT NULL,
            public_description TEXT DEFAULT NULL,
            admin_notes TEXT DEFAULT NULL,
            payment_status ENUM('pending_check','check_received','payment_confirmed') NOT NULL DEFAULT 'pending_check',
            approval_status ENUM('pending_review','approved','rejected','published') NOT NULL DEFAULT 'pending_review',
            reviewed_by_user_id INT DEFAULT NULL,
            reviewed_at TIMESTAMP NULL DEFAULT NULL,
            approved_at TIMESTAMP NULL DEFAULT NULL,
            rejected_at TIMESTAMP NULL DEFAULT NULL,
            check_received_at TIMESTAMP NULL DEFAULT NULL,
            payment_confirmed_at TIMESTAMP NULL DEFAULT NULL,
            published_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_sponsor_applications_program (program_id, created_at),
            INDEX idx_sponsor_applications_status (approval_status, payment_status, created_at),
            INDEX idx_sponsor_applications_level (sponsorship_level_slug, sponsorship_amount),
            CONSTRAINT fk_sponsor_applications_program
                FOREIGN KEY (program_id) REFERENCES sponsor_programs(id) ON DELETE CASCADE,
            CONSTRAINT fk_sponsor_applications_reviewer
                FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    sponsor_seed_defaults();
    $ready = true;
}

function sponsor_seed_defaults(): void
{
    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO sponsor_programs
            (slug, name, edition_name, headline, subheadline, registration_opens, winners_announced, school_impact_grant_amount, student_scholarship_amount, educator_award_label, age_range, grade_range, is_active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE
            name = VALUES(name),
            edition_name = VALUES(edition_name),
            headline = VALUES(headline),
            subheadline = VALUES(subheadline),
            registration_opens = VALUES(registration_opens),
            winners_announced = VALUES(winners_announced),
            school_impact_grant_amount = VALUES(school_impact_grant_amount),
            student_scholarship_amount = VALUES(student_scholarship_amount),
            educator_award_label = VALUES(educator_award_label),
            age_range = VALUES(age_range),
            grade_range = VALUES(grade_range),
            is_active = VALUES(is_active),
            updated_at = NOW()'
    );
    $stmt->execute([
        'leave-it-better-than-you-found-it-2026',
        'Leave It Better Than You Found It',
        '1st Annual Student Impact Challenge',
        'Support New York’s Next Generation of Problem Solvers',
        'Help students ages 10–20 develop leadership, entrepreneurship, communication, and problem-solving skills while creating positive change in their communities.',
        '2026-06-25',
        '2027-05-12',
        25000,
        10000,
        'All-Inclusive Educator Recognition Award',
        '10-20',
        'Elementary–College',
    ]);

    $programStmt = $pdo->prepare(
        'SELECT id, slug, name, edition_name, headline, subheadline, registration_opens, winners_announced,
                school_impact_grant_amount, student_scholarship_amount, educator_award_label, age_range, grade_range, is_active
         FROM sponsor_programs
         WHERE slug = ?
         LIMIT 1'
    );
    $programStmt->execute(['leave-it-better-than-you-found-it-2026']);
    $program = $programStmt->fetch();
    if (!$program) {
        return;
    }
    $levelStmt = $pdo->prepare(
        'INSERT IGNORE INTO sponsorship_levels (program_id, slug, name, minimum_amount, sort_order)
         VALUES (?, ?, ?, ?, ?)'
    );
    $levels = [
        ['community_partner', 'Community Partner', 1000, 1],
        ['silver_sponsor', 'Silver Sponsor', 5000, 2],
        ['gold_sponsor', 'Gold Sponsor', 10000, 3],
        ['presenting_sponsor', 'Presenting Sponsor', 25000, 4],
        ['custom_sponsorship', 'Custom Sponsorship Amount', 0, 5],
    ];
    foreach ($levels as [$slug, $name, $minimum, $order]) {
        $levelStmt->execute([(int) $program['id'], $slug, $name, $minimum, $order]);
    }

    $pdo->exec('UPDATE sponsor_programs SET is_active = CASE WHEN id = ' . (int) $program['id'] . ' THEN 1 ELSE 0 END');
}

function sponsor_current_program(): array
{
    sponsor_ensure_schema();
    $stmt = db()->query(
        'SELECT id, slug, name, edition_name, headline, subheadline, registration_opens, winners_announced,
                school_impact_grant_amount, student_scholarship_amount, educator_award_label, age_range, grade_range, is_active
         FROM sponsor_programs
         WHERE is_active = 1
         ORDER BY id DESC
         LIMIT 1'
    );
    $program = $stmt->fetch();
    if ($program) {
        return $program;
    }

    return [
        'id' => 0,
        'slug' => 'leave-it-better-than-you-found-it-2026',
        'name' => 'Leave It Better Than You Found It',
        'edition_name' => '1st Annual Student Impact Challenge',
        'headline' => 'Support New York’s Next Generation of Problem Solvers',
        'subheadline' => 'Help students ages 10–20 develop leadership, entrepreneurship, communication, and problem-solving skills while creating positive change in their communities.',
        'registration_opens' => '2026-06-25',
        'winners_announced' => '2027-05-12',
        'school_impact_grant_amount' => 25000,
        'student_scholarship_amount' => 10000,
        'educator_award_label' => 'All-Inclusive Educator Recognition Award',
        'age_range' => '10-20',
        'grade_range' => 'Elementary–College',
        'is_active' => 1,
    ];
}

function sponsor_program_levels(int $programId): array
{
    sponsor_ensure_schema();
    $stmt = db()->prepare(
        'SELECT id, slug, name, minimum_amount, sort_order
         FROM sponsorship_levels
         WHERE program_id = ?
         ORDER BY sort_order ASC, id ASC'
    );
    $stmt->execute([$programId]);
    return $stmt->fetchAll();
}

function sponsor_level_index(int $programId): array
{
    $index = [];
    foreach (sponsor_program_levels($programId) as $level) {
        $index[(string) $level['slug']] = $level;
    }
    return $index;
}

function sponsor_decode_json(?string $jsonText): array
{
    if (!$jsonText) {
        return [];
    }
    $decoded = json_decode($jsonText, true);
    return is_array($decoded) ? array_values($decoded) : [];
}

function sponsor_normalize_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '') {
        return null;
    }
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    return filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
}

function sponsor_public_description(string $bio, string $fallback = ''): string
{
    $source = trim($fallback) !== '' ? trim($fallback) : trim($bio);
    if ($source === '') {
        return '';
    }
    if (function_exists('mb_substr')) {
        return mb_substr($source, 0, 220);
    }
    return substr($source, 0, 220);
}

function sponsor_current_program_payload(): array
{
    $program = sponsor_current_program();
    $levels = sponsor_program_levels((int) $program['id']);

    $countStmt = db()->prepare(
        "SELECT COUNT(*) FROM sponsor_applications
         WHERE program_id = ? AND approval_status = 'published'"
    );
    $countStmt->execute([(int) $program['id']]);

    return [
        'program' => [
            'id' => (int) $program['id'],
            'slug' => (string) $program['slug'],
            'name' => (string) $program['name'],
            'edition_name' => $program['edition_name'],
            'headline' => (string) $program['headline'],
            'subheadline' => (string) $program['subheadline'],
            'registration_opens' => $program['registration_opens'],
            'winners_announced' => $program['winners_announced'],
            'school_impact_grant_amount' => (float) $program['school_impact_grant_amount'],
            'student_scholarship_amount' => (float) $program['student_scholarship_amount'],
            'educator_award_label' => (string) $program['educator_award_label'],
            'age_range' => (string) $program['age_range'],
            'grade_range' => (string) $program['grade_range'],
            'is_active' => (int) $program['is_active'],
            'levels' => $levels,
            'published_sponsor_count' => (int) $countStmt->fetchColumn(),
        ],
        'organizationTypes' => sponsor_organization_types(),
        'interestOptions' => sponsor_interest_options(),
        'paymentInstructions' => sponsor_payment_instruction_lines(),
    ];
}

function sponsor_application_admin_row(array $row): array
{
    if ($row === []) {
        return [];
    }

    return [
        'id' => (int) $row['id'],
        'program_id' => (int) $row['program_id'],
        'program_name' => $row['program_name'] ?? null,
        'program_edition_name' => $row['program_edition_name'] ?? null,
        'organization_name' => (string) $row['organization_name'],
        'contact_person' => (string) $row['contact_person'],
        'title_position' => $row['title_position'] ?? null,
        'email_address' => (string) $row['email_address'],
        'phone_number' => (string) $row['phone_number'],
        'website' => $row['website'] ?: null,
        'street_address' => (string) $row['street_address'],
        'city' => (string) $row['city'],
        'state' => (string) $row['state'],
        'zip_code' => (string) $row['zip_code'],
        'organization_type' => (string) $row['organization_type'],
        'logo_url' => $row['logo_url'] ?: null,
        'company_bio' => (string) $row['company_bio'],
        'support_reason' => (string) $row['support_reason'],
        'sponsorship_level_slug' => (string) $row['sponsorship_level_slug'],
        'sponsorship_level_name' => (string) $row['sponsorship_level_name'],
        'sponsorship_amount' => (float) $row['sponsorship_amount'],
        'custom_amount' => (int) $row['custom_amount'],
        'interests' => sponsor_decode_json($row['interests_json'] ?? null),
        'public_description' => $row['public_description'] ?? null,
        'admin_notes' => $row['admin_notes'] ?? null,
        'payment_status' => (string) $row['payment_status'],
        'approval_status' => (string) $row['approval_status'],
        'reviewed_by_user_id' => isset($row['reviewed_by_user_id']) && $row['reviewed_by_user_id'] !== null ? (int) $row['reviewed_by_user_id'] : null,
        'reviewed_by_name' => $row['reviewed_by_name'] ?? null,
        'reviewed_at' => $row['reviewed_at'] ?? null,
        'approved_at' => $row['approved_at'] ?? null,
        'rejected_at' => $row['rejected_at'] ?? null,
        'check_received_at' => $row['check_received_at'] ?? null,
        'payment_confirmed_at' => $row['payment_confirmed_at'] ?? null,
        'published_at' => $row['published_at'] ?? null,
        'created_at' => $row['created_at'] ?? null,
        'updated_at' => $row['updated_at'] ?? null,
        'level_minimum_amount' => isset($row['level_minimum_amount']) ? (float) $row['level_minimum_amount'] : null,
        'level_sort_order' => isset($row['level_sort_order']) && $row['level_sort_order'] !== null ? (int) $row['level_sort_order'] : null,
    ];
}

function sponsor_public_sponsors_payload(): array
{
    $program = sponsor_current_program();
    $levels = sponsor_program_levels((int) $program['id']);

    $stmt = db()->prepare(
        "SELECT sa.id, sa.organization_name, sa.website, sa.logo_url, sa.company_bio, sa.public_description,
                sa.sponsorship_level_slug, sa.sponsorship_level_name, sa.sponsorship_amount, sa.created_at,
                sl.sort_order
         FROM sponsor_applications sa
         LEFT JOIN sponsorship_levels sl
           ON sl.program_id = sa.program_id AND sl.slug = sa.sponsorship_level_slug
         WHERE sa.program_id = ? AND sa.approval_status = 'published'
         ORDER BY COALESCE(sl.sort_order, 999) ASC, sa.sponsorship_amount DESC, sa.organization_name ASC"
    );
    $stmt->execute([(int) $program['id']]);
    $rows = $stmt->fetchAll();

    $grouped = [];
    foreach ($levels as $level) {
        $grouped[(string) $level['slug']] = [
            'slug' => (string) $level['slug'],
            'name' => (string) $level['name'],
            'minimum_amount' => (float) $level['minimum_amount'],
            'sort_order' => (int) $level['sort_order'],
            'sponsors' => [],
        ];
    }

    foreach ($rows as $row) {
        $slug = (string) $row['sponsorship_level_slug'];
        if (!isset($grouped[$slug])) {
            $grouped[$slug] = [
                'slug' => $slug,
                'name' => (string) $row['sponsorship_level_name'],
                'minimum_amount' => 0,
                'sort_order' => (int) ($row['sort_order'] ?? 999),
                'sponsors' => [],
            ];
        }
        $grouped[$slug]['sponsors'][] = [
            'id' => (int) $row['id'],
            'organization_name' => (string) $row['organization_name'],
            'website' => $row['website'] ?: null,
            'logo_url' => $row['logo_url'] ?: null,
            'sponsorship_level_slug' => $slug,
            'sponsorship_level_name' => (string) $row['sponsorship_level_name'],
            'sponsorship_amount' => (float) $row['sponsorship_amount'],
            'short_description' => sponsor_public_description((string) ($row['company_bio'] ?? ''), (string) ($row['public_description'] ?? '')),
            'badge' => 'Founding Sponsor',
            'created_at' => $row['created_at'],
        ];
    }

    uasort($grouped, static fn(array $a, array $b): int => (int) $a['sort_order'] <=> (int) $b['sort_order']);

    return [
        'program' => [
            'id' => (int) $program['id'],
            'slug' => (string) $program['slug'],
            'name' => (string) $program['name'],
            'edition_name' => $program['edition_name'],
            'headline' => (string) $program['headline'],
            'subheadline' => (string) $program['subheadline'],
            'registration_opens' => $program['registration_opens'],
            'winners_announced' => $program['winners_announced'],
            'school_impact_grant_amount' => (float) $program['school_impact_grant_amount'],
            'student_scholarship_amount' => (float) $program['student_scholarship_amount'],
            'educator_award_label' => (string) $program['educator_award_label'],
            'age_range' => (string) $program['age_range'],
            'grade_range' => (string) $program['grade_range'],
            'is_active' => (int) $program['is_active'],
            'levels' => $levels,
        ],
        'tiers' => array_values($grouped),
    ];
}

function sponsor_confirmation_email_body(array $application, array $program): string
{
    return implode("\n", [
        'Thank you for your sponsorship interest.',
        '',
        'We received your application for the ' . ($program['edition_name'] ?: $program['name']) . '.',
        '',
        'Organization: ' . $application['organization_name'],
        'Contact Person: ' . $application['contact_person'],
        'Sponsorship Level: ' . $application['sponsorship_level_name'],
        'Sponsorship Amount: $' . number_format((float) $application['sponsorship_amount'], 2),
        '',
        'Next Steps:',
        '1. Mail your sponsorship check using the instructions below.',
        '2. Our team will review your application and confirm when your payment is received.',
        '3. Approved and published sponsors will be recognized publicly on the Founding Sponsors page.',
        '',
        sponsor_payment_instruction_text(),
        '',
        'Contact Information:',
        trim((string) env('NOTIFY_EMAIL', '')) !== '' ? trim((string) env('NOTIFY_EMAIL', '')) : mail_from_address(),
        '',
        'Thank you,',
        'FrantzCoutard.com',
    ]);
}

function sponsor_send_confirmation_email(array $application, array $program): void
{
    $subject = 'Thank You For Your Sponsorship Interest';
    $bodyText = sponsor_confirmation_email_body($application, $program);
    try {
        $built = email_admin_notification($subject, $bodyText);
        queue_themed_mail('sponsor_interest', (string) $application['email_address'], $built);
    } catch (Throwable $e) {
        // Sponsor applications should not fail when email delivery is unavailable.
    }
}

function new_school_generate_participant_id(): string
{
    $pdo = db();

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $candidate = (string) random_int(10000000, 99999999);
        $stmt = $pdo->prepare('SELECT 1 FROM new_school_students WHERE participant_id = ? LIMIT 1');
        $stmt->execute([$candidate]);
        if (!$stmt->fetchColumn()) {
            return $candidate;
        }
    }

    return (string) random_int(10000000, 99999999);
}

function new_school_generate_qr_token(): string
{
    return bin2hex(random_bytes(16));
}

function new_school_qr_url(string $token): string
{
    return '/new-school/parent/' . rawurlencode($token);
}

/** Unique share code for a student's referral link (10 hex chars). */
function new_school_generate_referral_code(): string
{
    $pdo = db();
    for ($i = 0; $i < 20; $i++) {
        $code = bin2hex(random_bytes(5));
        $stmt = $pdo->prepare('SELECT 1 FROM new_school_students WHERE referral_code = ? LIMIT 1');
        $stmt->execute([$code]);
        if (!$stmt->fetchColumn()) {
            return $code;
        }
    }
    return bin2hex(random_bytes(8));
}

/** Resolve a referral code to the referrer's student id (null if unknown). */
function new_school_referrer_id_by_code(string $code): ?int
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT id FROM new_school_students WHERE referral_code = ? LIMIT 1');
    $stmt->execute([$code]);
    $id = $stmt->fetchColumn();
    return $id ? (int) $id : null;
}

/* ============================================================================
 * Points engine (drives student + teacher rankings).
 *  - Each interview/project a student submits: student +5, their teacher +2 (auto).
 *  - On admin approval: admin awards a bonus — student up to 15, teacher up to 8 (default 3).
 * Points live in an idempotent ledger (one row per recipient/source/kind) so re-approving
 * REPLACES the bonus rather than stacking. A recipient's total = SUM(points).
 * ==========================================================================*/
const NS_POINTS_STUDENT_AUTO = 5;
const NS_POINTS_TEACHER_AUTO = 2;
const NS_POINTS_STUDENT_BONUS_MAX = 15;
const NS_POINTS_TEACHER_BONUS_MAX = 8;
const NS_POINTS_TEACHER_BONUS_DEFAULT = 3;
// Referral: the referrer earns this once the friend they invited is teacher-approved.
const NS_POINTS_STUDENT_REFERRAL = 10;

/* ============================================================
   Terms & Conditions acceptance audit
   ============================================================ */

// Current version strings + document labels. Bump on text changes; historical rows
// keep the version that was in force when accepted.
const TERMS_CHALLENGE_VERSION        = 'Interim Terms v1 – June 2026';
const TERMS_GENERAL_PLATFORM_VERSION = 'Interim Terms v1 – June 2026';
const TERMS_WEBSITE_VERSION          = 'Interim Website Terms v1';
const TERMS_WEBSITE_LABEL            = 'Terms of Use & Privacy Notice';
const TERMS_GENERAL_PLATFORM_LABEL   = 'General Platform Terms';
const TERMS_CHALLENGE_LABELS = [
    'student' => 'Student Challenge Terms',
    'parent'  => 'Parent / Guardian Challenge Terms',
    'teacher' => 'Teacher Challenge Terms',
    'school'  => 'School Challenge Terms',
];

function terms_acceptances_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    db()->exec(
        "CREATE TABLE IF NOT EXISTS terms_acceptances (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT DEFAULT NULL,
            user_name VARCHAR(180) NOT NULL,
            email VARCHAR(160) NOT NULL,
            role VARCHAR(40) DEFAULT NULL,
            accept_type ENUM('challenge_role','general_platform','website') NOT NULL,
            terms_version VARCHAR(120) NOT NULL,
            signature_name VARCHAR(180) DEFAULT NULL,
            document_label VARCHAR(200) DEFAULT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            user_agent VARCHAR(500) DEFAULT NULL,
            accepted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_terms_user (user_id, accepted_at),
            INDEX idx_terms_email (email, accepted_at),
            INDEX idx_terms_type_version (accept_type, terms_version, accepted_at),
            CONSTRAINT fk_terms_acceptances_user
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

/**
 * Record one Terms acceptance audit row. Captures IP/UA server-side and resolves
 * user_id from current_user() when not supplied. NEVER throws — auditing must never
 * break the primary user action. Returns the inserted id, or 0 on no-op/failure.
 */
function record_terms_acceptance(array $args): int
{
    $acceptType   = (string) ($args['accept_type'] ?? '');
    $termsVersion = trim((string) ($args['terms_version'] ?? ''));
    if (!in_array($acceptType, ['challenge_role', 'general_platform', 'website'], true) || $termsVersion === '') {
        return 0;
    }

    $user = null;
    if (array_key_exists('user_id', $args) && $args['user_id'] !== null) {
        $userId = (int) $args['user_id'];
    } else {
        $user = current_user();
        $userId = $user ? (int) $user['id'] : null;
    }

    $userName = trim((string) ($args['user_name'] ?? ($user['full_name'] ?? '')));
    $email    = strtolower(trim((string) ($args['email'] ?? ($user['email'] ?? ''))));
    $role     = (isset($args['role']) && $args['role'] !== null && $args['role'] !== '') ? (string) $args['role'] : null;
    $signature = (isset($args['signature_name']) && trim((string) $args['signature_name']) !== '')
        ? trim((string) $args['signature_name'])
        : ($userName !== '' ? $userName : null);
    $documentLabel = (isset($args['document_label']) && trim((string) $args['document_label']) !== '')
        ? trim((string) $args['document_label'])
        : null;

    if ($userName === '' || $email === '') {
        return 0;
    }

    try {
        terms_acceptances_ensure_schema();
        $stmt = db()->prepare(
            'INSERT INTO terms_acceptances
                (user_id, user_name, email, role, accept_type, terms_version,
                 signature_name, document_label, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            substr($userName, 0, 180),
            substr($email, 0, 160),
            $role !== null ? substr($role, 0, 40) : null,
            $acceptType,
            substr($termsVersion, 0, 120),
            $signature !== null ? substr($signature, 0, 180) : null,
            $documentLabel !== null ? substr($documentLabel, 0, 200) : null,
            client_ip(),
            client_user_agent(),
        ]);
        return (int) db()->lastInsertId();
    } catch (Throwable $e) {
        error_log('record_terms_acceptance() failed: ' . $e->getMessage());
        return 0;
    }
}

/** Record the three acceptance rows (challenge role + general platform + website) for a registration. */
function record_registration_terms(int $userId, string $name, string $email, string $role, string $signature, array $body): void
{
    $challengeVersion = field($body, 'terms_version') ?: TERMS_CHALLENGE_VERSION;
    $websiteVersion = field($body, 'website_terms_version') ?: TERMS_WEBSITE_VERSION;
    $base = [
        'user_id' => $userId,
        'user_name' => $name,
        'email' => $email,
        'role' => $role,
        'signature_name' => $signature !== '' ? $signature : $name,
    ];
    record_terms_acceptance($base + ['accept_type' => 'challenge_role', 'terms_version' => $challengeVersion, 'document_label' => TERMS_CHALLENGE_LABELS[$role] ?? 'Challenge Terms']);
    record_terms_acceptance($base + ['accept_type' => 'general_platform', 'terms_version' => TERMS_GENERAL_PLATFORM_VERSION, 'document_label' => TERMS_GENERAL_PLATFORM_LABEL]);
    record_terms_acceptance($base + ['accept_type' => 'website', 'terms_version' => $websiteVersion, 'document_label' => TERMS_WEBSITE_LABEL]);
}

/**
 * Parent approval chain columns on new_school_parents (lazy migration).
 * link_status: pending_student → student confirms → pending_teacher → teacher approves → approved.
 * CREATE/ALTER causes an implicit COMMIT, so never call inside a transaction.
 */
function new_school_parents_ensure_link_columns(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    try {
        $has = db()->query("SHOW COLUMNS FROM new_school_parents LIKE 'link_status'")->fetchColumn();
        if (!$has) {
            db()->exec(
                "ALTER TABLE new_school_parents
                 ADD COLUMN link_status ENUM('pending_student','pending_teacher','approved','rejected') NOT NULL DEFAULT 'pending_student' AFTER consent_checked,
                 ADD COLUMN student_confirmed_at TIMESTAMP NULL DEFAULT NULL AFTER link_status"
            );
            // Existing (previously auto-approved) parents keep access.
            db()->exec("UPDATE new_school_parents SET link_status = 'approved' WHERE approved_at IS NOT NULL");
        }
    } catch (\Throwable $e) {
        // best-effort; column may already exist
    }
    $ready = true;
}

/**
 * Admin ⇄ user chat. One thread per non-admin user (thread_user_id = users.id);
 * any admin replies. "Clear chat" is one-sided: each side stores a cleared_at and
 * only sees messages newer than its own marker (the other side keeps the history).
 */
function new_school_chat_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    db()->exec(
        "CREATE TABLE IF NOT EXISTS new_school_chat_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            thread_user_id INT NOT NULL,
            sender ENUM('user','admin') NOT NULL,
            sender_user_id INT NULL,
            body TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ns_chat_thread (thread_user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    try {
        $has = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'new_school_chat_messages' AND COLUMN_NAME = 'attachment_url'")->fetchColumn();
        if ((int) $has === 0) db()->exec("ALTER TABLE new_school_chat_messages ADD COLUMN attachment_url VARCHAR(255) DEFAULT NULL");
    } catch (Throwable $e) { if (app_debug()) error_log('ns_chat attachment_url: ' . $e->getMessage()); }
    db()->exec(
        "CREATE TABLE IF NOT EXISTS new_school_chat_clears (
            thread_user_id INT NOT NULL,
            side ENUM('user','admin') NOT NULL,
            cleared_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (thread_user_id, side)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

/** Messages in a thread visible to one side (respecting that side's clear marker). */
function new_school_chat_fetch(int $threadUserId, string $side): array
{
    $stmt = db()->prepare('SELECT cleared_at FROM new_school_chat_clears WHERE thread_user_id = ? AND side = ? LIMIT 1');
    $stmt->execute([$threadUserId, $side]);
    $clearedAt = $stmt->fetchColumn();
    if ($clearedAt !== false) {
        $q = db()->prepare('SELECT id, sender, body, attachment_url, created_at FROM new_school_chat_messages WHERE thread_user_id = ? AND created_at > ? ORDER BY created_at ASC, id ASC');
        $q->execute([$threadUserId, (string) $clearedAt]);
    } else {
        $q = db()->prepare('SELECT id, sender, body, attachment_url, created_at FROM new_school_chat_messages WHERE thread_user_id = ? ORDER BY created_at ASC, id ASC');
        $q->execute([$threadUserId]);
    }
    return $q->fetchAll();
}

/** Record a one-sided clear marker (hides earlier messages for that side only). */
function new_school_chat_clear(int $threadUserId, string $side): void
{
    db()->prepare('INSERT INTO new_school_chat_clears (thread_user_id, side, cleared_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE cleared_at = NOW()')
        ->execute([$threadUserId, $side]);
}

/* ============================================================================
 * Scholarship intake questionnaire.
 * Each student answers a short set of essay questions ONCE before they can log
 * interviews or submit their final project. Answers (a JSON array of
 * {key, question, answer}) are stored per student and shown to the admin
 * alongside every interview/project the student submits.
 * ==========================================================================*/

// Max words allowed per answer (owner-specified limit).
const NS_SCHOLARSHIP_WORD_LIMIT = 500;

function new_school_scholarship_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    db()->exec(
        "CREATE TABLE IF NOT EXISTS new_school_scholarship_answers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            student_id INT NOT NULL,
            answers LONGTEXT NOT NULL,
            completed_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_ns_scholarship_student (student_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

/** Count words in an answer (used to enforce the per-answer limit). */
function new_school_word_count(string $text): int
{
    $trimmed = trim($text);
    if ($trimmed === '') {
        return 0;
    }
    return count(preg_split('/\s+/u', $trimmed) ?: []);
}

/** Decoded scholarship record for a student, or null if not answered yet. */
function new_school_scholarship_fetch(int $studentId): ?array
{
    new_school_scholarship_ensure_schema();
    $stmt = db()->prepare('SELECT answers, completed_at FROM new_school_scholarship_answers WHERE student_id = ? LIMIT 1');
    $stmt->execute([$studentId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $decoded = json_decode((string) $row['answers'], true);
    return [
        'answers' => is_array($decoded) ? $decoded : [],
        'completed_at' => $row['completed_at'],
        'completed' => !empty($row['completed_at']),
    ];
}

/** True once the student has finished the questionnaire. */
function new_school_scholarship_completed(int $studentId): bool
{
    $record = new_school_scholarship_fetch($studentId);
    return $record !== null && !empty($record['completed']);
}

/**
 * Validate + persist a student's answers. $items is a list of
 * {key, question, answer}. Throws RuntimeException (422-friendly) on bad input.
 */
function new_school_scholarship_save(int $studentId, array $items): array
{
    new_school_scholarship_ensure_schema();
    $clean = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $key = trim((string) ($item['key'] ?? ''));
        $question = trim((string) ($item['question'] ?? ''));
        $answer = trim((string) ($item['answer'] ?? ''));
        if ($key === '' || $question === '') {
            continue;
        }
        if ($answer === '') {
            throw new RuntimeException('Please answer every question before you finish.');
        }
        if (new_school_word_count($answer) > NS_SCHOLARSHIP_WORD_LIMIT) {
            throw new RuntimeException('Each answer must be ' . NS_SCHOLARSHIP_WORD_LIMIT . ' words or fewer.');
        }
        $clean[] = ['key' => $key, 'question' => $question, 'answer' => $answer];
    }
    if ($clean === []) {
        throw new RuntimeException('Please answer the scholarship questions before you finish.');
    }
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    db()->prepare(
        'INSERT INTO new_school_scholarship_answers (student_id, answers, completed_at)
         VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE answers = VALUES(answers), completed_at = NOW(), updated_at = NOW()'
    )->execute([$studentId, $json]);

    return new_school_scholarship_fetch($studentId) ?? ['answers' => $clean, 'completed' => true, 'completed_at' => null];
}

/** Map of student_id => decoded scholarship record, for the admin summary. */
function new_school_fetch_scholarship_by_student_ids(array $studentIds): array
{
    new_school_scholarship_ensure_schema();
    $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0));
    if ($studentIds === []) {
        return [];
    }
    $stmt = db()->prepare(
        'SELECT student_id, answers, completed_at FROM new_school_scholarship_answers
         WHERE student_id IN (' . new_school_placeholder_list(count($studentIds)) . ')'
    );
    $stmt->execute($studentIds);
    $out = [];
    foreach ($stmt->fetchAll() as $row) {
        $decoded = json_decode((string) $row['answers'], true);
        $out[(int) $row['student_id']] = [
            'answers' => is_array($decoded) ? $decoded : [],
            'completed_at' => $row['completed_at'],
            'completed' => !empty($row['completed_at']),
        ];
    }
    return $out;
}

function new_school_points_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    db()->exec(
        "CREATE TABLE IF NOT EXISTS new_school_points (
            id INT AUTO_INCREMENT PRIMARY KEY,
            recipient_role ENUM('student','teacher') NOT NULL,
            recipient_id INT NOT NULL,
            source_type ENUM('interview','project','referral') NOT NULL,
            source_id INT NOT NULL,
            kind ENUM('auto','bonus') NOT NULL,
            points INT NOT NULL DEFAULT 0,
            awarded_by_user_id INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_points_source (recipient_role, recipient_id, source_type, source_id, kind),
            INDEX idx_points_recipient (recipient_role, recipient_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

function new_school_points_award(string $role, int $recipientId, string $sourceType, int $sourceId, string $kind, int $points, ?int $awardedBy = null): void
{
    if ($recipientId <= 0 || $sourceId <= 0) {
        return;
    }
    if (!in_array($role, ['student', 'teacher'], true)
        || !in_array($sourceType, ['interview', 'project', 'referral'], true)
        || !in_array($kind, ['auto', 'bonus'], true)) {
        return;
    }
    new_school_points_ensure_schema();
    $stmt = db()->prepare(
        'INSERT INTO new_school_points (recipient_role, recipient_id, source_type, source_id, kind, points, awarded_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            updated_at = IF(points <> VALUES(points) OR NOT (awarded_by_user_id <=> VALUES(awarded_by_user_id)), NOW(), updated_at),
            points = VALUES(points),
            awarded_by_user_id = VALUES(awarded_by_user_id)'
    );
    $stmt->execute([$role, $recipientId, $sourceType, $sourceId, $kind, $points, $awardedBy]);
    // Only invalidate the rankings cache when this actually inserted or changed a row.
    // Auto-awards (e.g. the referral award) re-run on every dashboard load, so an
    // unconditional dirty flag would rebuild the cache on each page view for no reason.
    if ($stmt->rowCount() > 0) {
        $GLOBALS['__ns_points_dirty'] = true;
    }
}

function new_school_points_clear(string $sourceType, int $sourceId, string $kind): void
{
    if ($sourceId <= 0) {
        return;
    }
    new_school_points_ensure_schema();
    $stmt = db()->prepare('DELETE FROM new_school_points WHERE source_type = ? AND source_id = ? AND kind = ?');
    $stmt->execute([$sourceType, $sourceId, $kind]);
    // Only invalidate the rankings cache when a row was actually removed — this is called
    // on every status refresh, so a blind dirty flag would rebuild the cache for nothing.
    if ($stmt->rowCount() > 0) {
        $GLOBALS['__ns_points_dirty'] = true;
    }
}

function new_school_points_teacher_for_student(int $studentId): int
{
    $stmt = db()->prepare('SELECT teacher_id FROM new_school_students WHERE id = ? LIMIT 1');
    $stmt->execute([$studentId]);
    $row = $stmt->fetch();
    return $row ? (int) ($row['teacher_id'] ?? 0) : 0;
}

function new_school_points_award_auto(int $studentId, string $sourceType, int $sourceId): void
{
    if ($studentId <= 0 || $sourceId <= 0) {
        return;
    }
    new_school_points_award('student', $studentId, $sourceType, $sourceId, 'auto', NS_POINTS_STUDENT_AUTO);
    $teacherId = new_school_points_teacher_for_student($studentId);
    if ($teacherId > 0) {
        new_school_points_award('teacher', $teacherId, $sourceType, $sourceId, 'auto', NS_POINTS_TEACHER_AUTO);
    }
}

function new_school_points_award_bonus(int $studentId, string $sourceType, int $sourceId, int $studentPoints, int $teacherPoints, ?int $awardedBy = null): void
{
    if ($studentId <= 0 || $sourceId <= 0) {
        return;
    }
    $studentPoints = max(0, min(NS_POINTS_STUDENT_BONUS_MAX, $studentPoints));
    $teacherPoints = max(0, min(NS_POINTS_TEACHER_BONUS_MAX, $teacherPoints));
    new_school_points_award('student', $studentId, $sourceType, $sourceId, 'bonus', $studentPoints, $awardedBy);
    $teacherId = new_school_points_teacher_for_student($studentId);
    if ($teacherId > 0) {
        new_school_points_award('teacher', $teacherId, $sourceType, $sourceId, 'bonus', $teacherPoints, $awardedBy);
    }
}

function new_school_points_totals_map(string $role): array
{
    static $cache = [];
    if (!empty($GLOBALS['__ns_points_dirty'])) {
        $cache = [];
        $GLOBALS['__ns_points_dirty'] = false;
    }
    if (array_key_exists($role, $cache)) {
        return $cache[$role];
    }
    new_school_points_ensure_schema();
    $stmt = db()->prepare('SELECT recipient_id, COALESCE(SUM(points), 0) AS total FROM new_school_points WHERE recipient_role = ? GROUP BY recipient_id');
    $stmt->execute([$role]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['recipient_id']] = (int) $row['total'];
    }
    $cache[$role] = $map;
    return $map;
}

function new_school_points_total(string $role, int $recipientId): int
{
    $map = new_school_points_totals_map($role);
    return (int) ($map[$recipientId] ?? 0);
}

/* ---------------- 215-point automatic dashboard model (Phase 2) ---------------- */

/** Supporting-material types => label. 5 points each, 6 types = 30 max. */
function ns_supporting_material_types(): array
{
    return [
        'business_card'          => 'Business Card',
        'photo'                  => 'Photo',
        'storefront_photo'       => 'Storefront Photo',
        'website_screenshot'     => 'Website Screenshot',
        'social_media_screenshot' => 'Social Media Screenshot',
        'flyer'                  => 'Flyer / Menu / Brochure',
    ];
}

/** Admin bonus points a student has been granted (ledger, kind='bonus'). */
function new_school_student_admin_bonus(int $studentId): int
{
    new_school_points_ensure_schema();
    $stmt = db()->prepare(
        "SELECT COALESCE(SUM(points), 0) FROM new_school_points WHERE recipient_role = 'student' AND kind = 'bonus' AND recipient_id = ?"
    );
    $stmt->execute([$studentId]);
    return (int) $stmt->fetchColumn();
}

/** Bulk map student_id => admin bonus total (for rankings). Cached per request. */
function new_school_student_bonus_map(): array
{
    static $cache = null;
    if ($cache !== null && empty($GLOBALS['__ns_points_dirty'])) {
        return $cache;
    }
    new_school_points_ensure_schema();
    $map = [];
    foreach (db()->query("SELECT recipient_id, COALESCE(SUM(points),0) AS t FROM new_school_points WHERE recipient_role='student' AND kind='bonus' GROUP BY recipient_id")->fetchAll() as $r) {
        $map[(int) $r['recipient_id']] = (int) $r['t'];
    }
    $cache = $map;
    return $map;
}

/** True when a submission row carries a completed AI / community bonus item. */
function ns_submission_has_ai(?array $sub): bool
{
    return $sub !== null && (trim((string) ($sub['ai_url'] ?? '')) !== '' || trim((string) ($sub['ai_note'] ?? '')) !== '');
}
function ns_submission_has_community(?array $sub): bool
{
    return $sub !== null && (trim((string) ($sub['community_url'] ?? '')) !== '' || trim((string) ($sub['community_note'] ?? '')) !== '');
}

/**
 * Compute the 215-point automatic breakdown from prepared parts.
 * Uses the student's workflow gates (parent/school/teacher = 'approved'), the count
 * of signed ("verified") interviews, distinct supporting-material types, and the
 * submission's video / written / AI / community items.
 */
function new_school_automatic_parts(array $student, int $verifiedInterviews, int $materialTypes, ?array $sub): array
{
    return [
        'registered'   => true, // an existing student record = registered + email verified
        'parent_ok'    => (string) ($student['parent_consent_status'] ?? '') === 'approved',
        'school_ok'    => (string) ($student['school_approval_status'] ?? '') === 'approved',
        'teacher_ok'   => (string) ($student['teacher_approval_status'] ?? '') === 'approved',
        'verified_interviews' => max(0, $verifiedInterviews),
        'material_types'      => max(0, $materialTypes),
        'has_video'     => $sub !== null && trim((string) ($sub['video_url'] ?? '')) !== '',
        'has_written'   => $sub !== null && trim((string) ($sub['written_url'] ?? '')) !== '',
        'has_ai'        => ns_submission_has_ai($sub),
        'has_community' => ns_submission_has_community($sub),
    ];
}

function new_school_automatic_breakdown(array $p): array
{
    $rows = [
        ['registration',    'Student Registration',   $p['registered'] ? 5 : 0, 5],
        ['parent_consent',  'Parent Consent',          $p['parent_ok'] ? 10 : 0, 10],
        ['school_verified', 'School Verified',          $p['school_ok'] ? 10 : 0, 10],
        ['teacher_verified','Teacher Verified',         $p['teacher_ok'] ? 10 : 0, 10],
        ['interviews',      'Business Interviews',      min(10, (int) $p['verified_interviews']) * 10, 100],
        ['materials',       'Supporting Materials',     min(6, (int) $p['material_types']) * 5, 30],
        ['video',           'Video Upload',             $p['has_video'] ? 20 : 0, 20],
        ['written',         'Written Report',           $p['has_written'] ? 20 : 0, 20],
        ['ai_bonus',        'AI Demonstration (bonus)', $p['has_ai'] ? 10 : 0, 10],
        ['community_bonus', 'Community Service (bonus)', $p['has_community'] ? 10 : 0, 10],
    ];
    $breakdown = [];
    $total = 0;
    $maxTotal = 0;
    foreach ($rows as [$key, $label, $points, $max]) {
        $breakdown[] = ['key' => $key, 'label' => $label, 'points' => $points, 'max' => $max];
        $total += $points;
        $maxTotal += $max;
    }
    // Sum of the category maxima (5+10+10+10+100+30+20+20+10+10 = 225). The spec's
    // headline "215" under-counts one bonus; we expose the true achievable maximum.
    return ['breakdown' => $breakdown, 'total' => $total, 'max' => $maxTotal];
}

/**
 * Full dashboard points for one student: the 215 automatic breakdown + admin bonus.
 * `total` (= automatic + bonus) is the number shown on the dashboard, used for the
 * leaderboard, and fed into the judge final score.
 */
function new_school_dashboard_points(int $studentId, ?array $student = null): array
{
    if ($student === null) {
        $student = new_school_fetch_student_by_id($studentId);
    }
    if (!$student) {
        return ['breakdown' => [], 'automatic_total' => 0, 'admin_bonus' => 0, 'total' => 0, 'max' => 215];
    }

    $verified = 0;
    try {
        $vStmt = db()->prepare("SELECT COUNT(*) FROM new_school_business_interviews WHERE student_id = ? AND signature IS NOT NULL AND signature <> ''");
        $vStmt->execute([$studentId]);
        $verified = (int) $vStmt->fetchColumn();
    } catch (\Throwable $e) { /* signature column may not exist pre-migration */ }

    $mTypes = 0;
    try {
        $mStmt = db()->prepare('SELECT COUNT(DISTINCT material_type) FROM new_school_supporting_materials WHERE student_id = ?');
        $mStmt->execute([$studentId]);
        $mTypes = (int) $mStmt->fetchColumn();
    } catch (\Throwable $e) { /* table may not exist pre-migration */ }

    $sub = new_school_fetch_submission_by_student_id($studentId);
    $parts = new_school_automatic_parts($student, $verified, $mTypes, $sub);
    $bd = new_school_automatic_breakdown($parts);
    $bonus = new_school_student_admin_bonus($studentId);

    return [
        'breakdown' => $bd['breakdown'],
        'automatic_total' => $bd['total'],
        'admin_bonus' => $bonus,
        'total' => $bd['total'] + $bonus,
        'max' => $bd['max'],
    ];
}

/* ---------------- Judge scoring (multi-judge rubric) ---------------- */

const NS_JUDGE_MAX_TOTAL = 135;

/** Rubric categories => [label, max points]. Order defines display order. */
function ns_judge_categories(): array
{
    return [
        'problem'             => ['Problem Identification', 20],
        'solution'            => ['Quality of Solution', 50],
        'creativity'          => ['Creativity & Innovation', 20],
        'supporting_evidence' => ['Supporting Evidence', 10],
        'community_impact'    => ['Community Impact', 20],
        'presentation'        => ['Presentation', 15],
    ];
}

/** Self-healing schema for the judge tables (safe if the migration hasn't run). */
function new_school_judge_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS new_school_judges (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL UNIQUE,
            display_name VARCHAR(120) NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS new_school_judge_scores (
            id INT AUTO_INCREMENT PRIMARY KEY,
            submission_id INT NOT NULL,
            judge_user_id INT NOT NULL,
            problem TINYINT UNSIGNED NOT NULL DEFAULT 0,
            solution TINYINT UNSIGNED NOT NULL DEFAULT 0,
            creativity TINYINT UNSIGNED NOT NULL DEFAULT 0,
            supporting_evidence TINYINT UNSIGNED NOT NULL DEFAULT 0,
            community_impact TINYINT UNSIGNED NOT NULL DEFAULT 0,
            presentation TINYINT UNSIGNED NOT NULL DEFAULT 0,
            total INT NOT NULL DEFAULT 0,
            notes TEXT DEFAULT NULL,
            status ENUM('draft','submitted') NOT NULL DEFAULT 'draft',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_judge_submission (submission_id, judge_user_id),
            KEY idx_judge_scores_submission (submission_id, status),
            KEY idx_judge_scores_judge (judge_user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

/** Clamp raw category inputs to their maxima and return [values, total]. */
function ns_judge_clamp_scores(array $scores): array
{
    $values = [];
    $total = 0;
    foreach (ns_judge_categories() as $key => [$label, $max]) {
        $v = max(0, min((int) $max, (int) ($scores[$key] ?? 0)));
        $values[$key] = $v;
        $total += $v;
    }
    return [$values, $total];
}

/** Insert or update one judge's score row for a submission (idempotent). */
function new_school_judge_score_upsert(int $submissionId, int $judgeUserId, array $scores, string $notes, string $status): array
{
    new_school_judge_ensure_schema();
    new_school_workflow_ensure_schema();
    [$values, $total] = ns_judge_clamp_scores($scores);
    $status = $status === 'submitted' ? 'submitted' : 'draft';

    // Capture the prior total for the audit trail.
    $prevStmt = db()->prepare('SELECT total FROM new_school_judge_scores WHERE submission_id = ? AND judge_user_id = ? LIMIT 1');
    $prevStmt->execute([$submissionId, $judgeUserId]);
    $prev = $prevStmt->fetchColumn();
    $oldTotal = $prev === false ? null : (int) $prev;

    $stmt = db()->prepare(
        'INSERT INTO new_school_judge_scores
            (submission_id, judge_user_id, problem, solution, creativity, supporting_evidence, community_impact, presentation, total, notes, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE
            problem = VALUES(problem), solution = VALUES(solution), creativity = VALUES(creativity),
            supporting_evidence = VALUES(supporting_evidence), community_impact = VALUES(community_impact),
            presentation = VALUES(presentation), total = VALUES(total), notes = VALUES(notes),
            status = VALUES(status), updated_at = NOW()'
    );
    $stmt->execute([
        $submissionId, $judgeUserId,
        $values['problem'], $values['solution'], $values['creativity'],
        $values['supporting_evidence'], $values['community_impact'], $values['presentation'],
        $total, $notes !== '' ? $notes : null, $status,
    ]);

    // Audit trail: log every create/update with the category detail.
    try {
        $detail = json_encode(['scores' => $values, 'status' => $status], JSON_UNESCAPED_SLASHES);
        db()->prepare(
            'INSERT INTO new_school_judge_score_audit (submission_id, judge_user_id, action, old_total, new_total, detail)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$submissionId, $judgeUserId, $oldTotal === null ? 'create' : 'update', $oldTotal, $total, $detail]);
    } catch (\Throwable $e) { /* audit is best-effort */ }

    return ['scores' => $values, 'total' => $total, 'status' => $status];
}

/** Average of submitted judge totals for a submission (null if none submitted). */
function new_school_judge_average(int $submissionId): ?float
{
    new_school_judge_ensure_schema();
    $stmt = db()->prepare(
        "SELECT AVG(total) FROM new_school_judge_scores WHERE submission_id = ? AND status = 'submitted'"
    );
    $stmt->execute([$submissionId]);
    $avg = $stmt->fetchColumn();
    return ($avg === null || $avg === false) ? null : round((float) $avg, 2);
}

/**
 * Final competition score for a submission.
 * automatic  = current automatic dashboard points for the student (swappable later)
 * judge_average = average of submitted judge totals (0-135), or null
 * final = automatic + round(judge_average)
 */
function new_school_final_score(int $submissionId, ?int $studentId = null): array
{
    if ($studentId === null) {
        $stmt = db()->prepare('SELECT student_id FROM new_school_submissions WHERE id = ? LIMIT 1');
        $stmt->execute([$submissionId]);
        $studentId = (int) $stmt->fetchColumn();
    }
    $automatic = $studentId > 0 ? new_school_dashboard_points($studentId)['total'] : 0;
    $avg = new_school_judge_average($submissionId);
    $final = $automatic + ($avg !== null ? (int) round($avg) : 0);
    return ['automatic' => $automatic, 'judge_average' => $avg, 'final' => $final];
}

/** All judges' score rows for a submission (admin breakdown), newest first. */
function new_school_judge_scores_for_submission(int $submissionId): array
{
    new_school_judge_ensure_schema();
    $stmt = db()->prepare(
        'SELECT js.*, u.full_name AS judge_name, u.email AS judge_email
         FROM new_school_judge_scores js
         JOIN users u ON u.id = js.judge_user_id
         WHERE js.submission_id = ?
         ORDER BY js.status DESC, js.updated_at DESC'
    );
    $stmt->execute([$submissionId]);
    return $stmt->fetchAll() ?: [];
}

/* ---------------- Judge workflow: settings, assignment, certification, reports ---------------- */

/** Self-healing schema for the workflow tables. */
function new_school_workflow_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $pdo = db();
    /* setting_value is TEXT, not VARCHAR(255): some settings hold JSON (the
       challenge timeline is well over 255 bytes). Truncating it produced invalid
       JSON, json_decode returned null, and the page silently fell back to the
       hardcoded defaults — so admin edits appeared to save and never showed up. */
    $pdo->exec("CREATE TABLE IF NOT EXISTS new_school_settings (setting_key VARCHAR(64) NOT NULL PRIMARY KEY, setting_value TEXT DEFAULT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Existing installs were created with VARCHAR(255) — widen them in place.
    try {
        $t = $pdo->query("SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'new_school_settings' AND COLUMN_NAME = 'setting_value'")->fetchColumn();
        if ($t !== false && strtolower((string) $t) !== 'text') {
            $pdo->exec("ALTER TABLE new_school_settings MODIFY setting_value TEXT DEFAULT NULL");
        }
    } catch (Throwable $e) { if (app_debug()) error_log('new_school_settings widen: ' . $e->getMessage()); }
    $pdo->exec("CREATE TABLE IF NOT EXISTS new_school_judge_assignments (id INT AUTO_INCREMENT PRIMARY KEY, judge_user_id INT NOT NULL, submission_id INT NOT NULL, status ENUM('assigned','recused') NOT NULL DEFAULT 'assigned', recuse_reason VARCHAR(255) DEFAULT NULL, assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, UNIQUE KEY uniq_judge_assignment (judge_user_id, submission_id), KEY idx_assignment_judge (judge_user_id, status), KEY idx_assignment_submission (submission_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS new_school_judge_score_audit (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, submission_id INT NOT NULL, judge_user_id INT NOT NULL, action VARCHAR(20) NOT NULL DEFAULT 'update', old_total INT DEFAULT NULL, new_total INT DEFAULT NULL, detail TEXT DEFAULT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_audit_submission (submission_id, created_at), KEY idx_audit_judge (judge_user_id, created_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS new_school_reports (id INT AUTO_INCREMENT PRIMARY KEY, submission_id INT DEFAULT NULL, reporter_user_id INT DEFAULT NULL, reason VARCHAR(80) NOT NULL, notes TEXT DEFAULT NULL, status ENUM('open','reviewed','dismissed') NOT NULL DEFAULT 'open', created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, KEY idx_reports_status (status, created_at), KEY idx_reports_submission (submission_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // ---- School-internal scoring pre-round (teacher/principal score → release top-3 to judges) ----
    // Teacher & principal score submissions internally; only released submissions reach judges.
    $addCol = static function (string $table, string $col, string $def) use ($pdo): void {
        try {
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$table' AND COLUMN_NAME = " . $pdo->quote($col))->fetchColumn();
            if ((int) $has === 0) $pdo->exec("ALTER TABLE $table ADD COLUMN $col $def");
        } catch (Throwable $e) { if (app_debug()) error_log("workflow addcol $table.$col: " . $e->getMessage()); }
    };
    // Judge visibility gate: a submission reaches judges only once released.
    $addCol('new_school_submissions', 'judge_released', 'TINYINT(1) NOT NULL DEFAULT 0');
    // Notifications: per-user targeting + judge/business as addressable roles (for the unified bell).
    $addCol('new_school_notifications', 'recipient_user_id', 'INT DEFAULT NULL');
    try { $pdo->exec("ALTER TABLE new_school_notifications MODIFY recipient_role ENUM('student','parent','school','teacher','admin','all','judge','business','fellow','sponsor','partner','media','volunteer') NOT NULL DEFAULT 'student'"); } catch (Throwable $e) { if (app_debug()) error_log('notif role enum: ' . $e->getMessage()); }
    // Some deploys (db/update.sql) created this table as latin1, so any title/
    // message containing an emoji or a non-Latin name throws on INSERT and 500s
    // the core action (chat send, offer create). Convert to utf8mb4 — but only
    // when it isn't already, so we don't rebuild the table on every request.
    try {
        $cs = $pdo->query(
            "SELECT ccsa.character_set_name FROM information_schema.TABLES t
             JOIN information_schema.COLLATION_CHARACTER_SET_APPLICABILITY ccsa ON ccsa.collation_name = t.table_collation
             WHERE t.table_schema = DATABASE() AND t.table_name = 'new_school_notifications' LIMIT 1"
        )->fetchColumn();
        if ($cs !== false && strtolower((string) $cs) !== 'utf8mb4') {
            $pdo->exec("ALTER TABLE new_school_notifications CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
    } catch (Throwable $e) { if (app_debug()) error_log('notif charset heal: ' . $e->getMessage()); }
    // Per-school marker that its top-3 have been released (idempotency + UI state).
    $addCol('new_school_schools', 'top3_released_at', 'TIMESTAMP NULL DEFAULT NULL');
    // Internal score rows — SEPARATE from new_school_judge_scores; never feeds the main ranking.
    $pdo->exec("CREATE TABLE IF NOT EXISTS new_school_internal_scores (
        id INT AUTO_INCREMENT PRIMARY KEY,
        submission_id INT NOT NULL,
        reviewer_user_id INT NOT NULL,
        reviewer_role ENUM('teacher','principal') NOT NULL,
        problem SMALLINT NOT NULL DEFAULT 0,
        solution SMALLINT NOT NULL DEFAULT 0,
        creativity SMALLINT NOT NULL DEFAULT 0,
        supporting_evidence SMALLINT NOT NULL DEFAULT 0,
        community_impact SMALLINT NOT NULL DEFAULT 0,
        presentation SMALLINT NOT NULL DEFAULT 0,
        total INT NOT NULL DEFAULT 0,
        notes TEXT DEFAULT NULL,
        status ENUM('draft','submitted') NOT NULL DEFAULT 'submitted',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_internal_reviewer (submission_id, reviewer_user_id),
        KEY idx_internal_submission (submission_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    /* One-time: move the saved submission deadline off the old 2026-08-25.
       The deadline lives in this table, so changing the code default alone left
       every install that had ever saved (or been seeded with) 2026-08-25 showing
       "0 days", phase=judging and "submissions closed" months before the
       published March 31, 2027 close. Runs once, recorded in app_meta, and only
       touches a row that is missing or still holds the old value — a date an
       admin chose on purpose is left alone, and so is any change made later. */
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_meta (meta_key VARCHAR(64) NOT NULL PRIMARY KEY, meta_value VARCHAR(255) DEFAULT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $done = $pdo->query("SELECT meta_value FROM app_meta WHERE meta_key = 'ns_deadline_moved_2027' LIMIT 1")->fetchColumn();
        if ($done === false) {
            $cur = $pdo->query("SELECT setting_value FROM new_school_settings WHERE setting_key = 'submission_deadline' LIMIT 1")->fetchColumn();
            if ($cur === false || $cur === null || trim((string) $cur) === '' || trim((string) $cur) === '2026-08-25') {
                $pdo->prepare("INSERT INTO new_school_settings (setting_key, setting_value) VALUES ('submission_deadline', '2027-03-31') ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()")->execute();
            }
            $pdo->exec("INSERT INTO app_meta (meta_key, meta_value) VALUES ('ns_deadline_moved_2027', '1') ON DUPLICATE KEY UPDATE meta_value = '1'");
        }
    } catch (Throwable $e) { if (app_debug()) error_log('ns deadline move: ' . $e->getMessage()); }
    $ready = true;
}

/** Read a challenge setting (string) with a default. */
function ns_setting_get(string $key, string $default = ''): string
{
    new_school_workflow_ensure_schema();
    $stmt = db()->prepare('SELECT setting_value FROM new_school_settings WHERE setting_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false || $v === null ? $default : (string) $v;
}

/** Write a challenge setting. */
function ns_setting_set(string $key, string $value): void
{
    new_school_workflow_ensure_schema();
    db()->prepare('INSERT INTO new_school_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()')
        ->execute([$key, $value]);
}

function ns_anonymous_judging(): bool
{
    return filter_var(ns_setting_get('anonymous_judging', 'false'), FILTER_VALIDATE_BOOLEAN);
}
function ns_results_published(): bool
{
    return filter_var(ns_setting_get('results_published', 'false'), FILTER_VALIDATE_BOOLEAN);
}

/** The date winners are announced, shown on the public challenge page. Was a
 *  literal in the overview payload, so no admin control could ever change it. */
function ns_winners_announced_date(): string
{
    $v = trim(ns_setting_get('winners_announced_date', ''));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : '2027-05-12';
}
function ns_winners_announced_date_save(string $date): string
{
    $date = trim($date);
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) json(['error' => 'Use a date like 2027-05-12.'], 422);
    ns_setting_set('winners_announced_date', $date);
    return ns_winners_announced_date();
}

/* ================= School-internal scoring pre-round ================= */

/**
 * School-internal ranking: every non-draft submission in the school, ranked by
 * the AVERAGE of its submitted internal (teacher + principal) scores. Scored
 * submissions rank above unscored; ties break by earliest submission. This is
 * fully separate from the main ranking (new_school_rank_students / final_score).
 */
function new_school_internal_rank(int $schoolId): array
{
    new_school_workflow_ensure_schema();
    $st = db()->prepare(
        "SELECT sub.id AS submission_id, s.id AS student_id, s.full_name,
                COUNT(isc.id) AS reviewers, COALESCE(AVG(isc.total),0) AS avg_total, sub.judge_released
         FROM new_school_students s
         JOIN new_school_submissions sub ON sub.student_id = s.id AND sub.status <> 'draft'
         LEFT JOIN new_school_internal_scores isc ON isc.submission_id = sub.id AND isc.status = 'submitted'
         WHERE s.school_id = ?
         GROUP BY sub.id, s.id, s.full_name, sub.judge_released, sub.submission_date
         ORDER BY (COUNT(isc.id) > 0) DESC, AVG(isc.total) DESC, sub.submission_date ASC, sub.id ASC"
    );
    $st->execute([$schoolId]);
    $out = []; $rank = 0;
    foreach ($st->fetchAll() as $r) {
        $rank++;
        $out[] = [
            'rank'           => $rank,
            'submission_id'  => (int) $r['submission_id'],
            'student_id'     => (int) $r['student_id'],
            'student_name'   => (string) ($r['full_name'] ?? 'Student'),
            'reviewers'      => (int) $r['reviewers'],
            'avg_total'      => round((float) $r['avg_total'], 1),
            'max_total'      => NS_JUDGE_MAX_TOTAL,
            'judge_released' => (int) $r['judge_released'] === 1,
            'is_top3'        => $rank <= 3,
        ];
    }
    return $out;
}

/**
 * Release a school's top-3 (by internal rank) to the judges. Atomic per-school
 * claim on top3_released_at prevents double-release across concurrent manual +
 * auto-release runs. Returns ['released'=>bool,'already'=>bool,'count'=>int].
 */
function new_school_release_top3(int $schoolId): array
{
    new_school_workflow_ensure_schema();
    $pdo = db();
    $claim = $pdo->prepare('UPDATE new_school_schools SET top3_released_at = NOW() WHERE id = ? AND top3_released_at IS NULL');
    $claim->execute([$schoolId]);
    if ($claim->rowCount() !== 1) return ['released' => false, 'already' => true, 'count' => 0];
    $ids = array_slice(array_map(static fn(array $r): int => $r['submission_id'], new_school_internal_rank($schoolId)), 0, 3);
    $n = 0;
    $u = $pdo->prepare('UPDATE new_school_submissions SET judge_released = 1 WHERE id = ?');
    $sidLookup = $pdo->prepare('SELECT student_id FROM new_school_submissions WHERE id = ? LIMIT 1');
    foreach ($ids as $sid) {
        $u->execute([$sid]); $n++;
        try {
            $sidLookup->execute([$sid]);
            $stId = (int) $sidLookup->fetchColumn();
            if ($stId > 0) new_school_add_notification($stId, 'student', 'advanced', 'Your project advanced! 🎉', 'Congratulations — your project was selected as a school top-3 and sent to the judges.', ['submission_id' => $sid]);
        } catch (Throwable $e) { /* non-fatal */ }
    }
    if ($n > 0) {
        try { new_school_add_notification(null, 'judge', 'submissions_released', 'New submissions to review', "$n new submission" . ($n === 1 ? '' : 's') . ' have been released for judging.'); } catch (Throwable $e) { /* non-fatal */ }
    }
    return ['released' => true, 'already' => false, 'count' => $n, 'submission_ids' => $ids];
}

/** The `internal` dashboard block for a teacher/principal: rank + release state + the viewer's own scores. */
function new_school_internal_dashboard_block(int $schoolId, int $viewerUserId): array
{
    new_school_workflow_ensure_schema();
    $released = null;
    try {
        $st = db()->prepare('SELECT top3_released_at FROM new_school_schools WHERE id = ? LIMIT 1');
        $st->execute([$schoolId]);
        $released = $st->fetchColumn() ?: null;
    } catch (Throwable $e) { /* ignore */ }
    // The viewer's own internal scores, keyed by submission_id.
    $mine = [];
    try {
        $ms = db()->prepare('SELECT submission_id, total FROM new_school_internal_scores WHERE reviewer_user_id = ?');
        $ms->execute([$viewerUserId]);
        foreach ($ms->fetchAll() as $r) { $mine[(int) $r['submission_id']] = (int) $r['total']; }
    } catch (Throwable $e) { /* ignore */ }
    return [
        'rank'             => new_school_internal_rank($schoolId),
        'top3_released_at' => $released,
        'my_scores'        => $mine,
        'max_total'        => NS_JUDGE_MAX_TOTAL,
    ];
}

/**
 * Deadline safety net: once the submission deadline has passed, auto-release the
 * top-3 for any school that never pressed the button. Lazy (no cron) — call from
 * hot read paths (judge queue, admin summary). Idempotent via the atomic claim.
 */
function ns_auto_release_due(): void
{
    try {
        new_school_workflow_ensure_schema();
        if (site_today() <= ns_submission_deadline()) return; // only after the deadline (judging phase)
        $pdo = db();
        $schools = $pdo->query(
            "SELECT DISTINCT s.school_id
             FROM new_school_students s
             JOIN new_school_submissions sub ON sub.student_id = s.id AND sub.status <> 'draft'
             JOIN new_school_schools sc ON sc.id = s.school_id
             WHERE sc.top3_released_at IS NULL AND s.school_id IS NOT NULL"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($schools as $sid) { new_school_release_top3((int) $sid); }
    } catch (Throwable $e) {
        if (app_debug()) error_log('ns_auto_release_due: ' . $e->getMessage());
    }
}

/* ---------------- Submission window (admin-editable deadline) ----------------
 * Registration and dashboards stay open always. This deadline only controls
 * whether students can still ADD business interviews or SUBMIT their project.
 */
function ns_submission_open_date(): string
{
    return ns_setting_get('submission_open_date', '2026-06-27');
}
function ns_submission_deadline(): string
{
    return ns_setting_get('submission_deadline', '2027-03-31');
}
function ns_submission_mode(): string
{
    $m = ns_setting_get('submission_mode', 'auto');
    return in_array($m, ['auto', 'open', 'closed'], true) ? $m : 'auto';
}
/** True when students can still submit interviews/projects (manual override wins over the date window). */
function ns_submissions_open(): bool
{
    $mode = ns_submission_mode();
    if ($mode === 'open') {
        return true;
    }
    if ($mode === 'closed') {
        return false;
    }
    // auto: today must fall within [open date, deadline] inclusive (YYYY-MM-DD compares lexically).
    $today = site_today();
    return $today >= ns_submission_open_date() && $today <= ns_submission_deadline();
}

/* ---------------- Public results / winners / award ceremony ---------------- */
/** Admin toggle: are the winners revealed on the public site yet? */
function ns_winners_published(): bool
{
    return filter_var(ns_setting_get('winners_published', 'false'), FILTER_VALIDATE_BOOLEAN);
}
/** Which lifecycle phase the public Results section should show. */
function ns_challenge_phase(): string
{
    if (ns_winners_published()) {
        return 'results';
    }
    if (site_today() > ns_submission_deadline()) {
        return 'judging';
    }
    return 'challenge';
}
/** Admin-editable award ceremony details shown once winners are published. */
function ns_award_ceremony(): array
{
    return [
        'date' => ns_setting_get('ceremony_date', ''),
        'venue' => ns_setting_get('ceremony_venue', ''),
        'description' => ns_setting_get('ceremony_description', ''),
        'link' => ns_setting_get('ceremony_link', ''),
    ];
}
function ns_award_ceremony_save(array $c): array
{
    ns_setting_set('ceremony_date', mb_substr(trim((string) ($c['date'] ?? '')), 0, 120));
    ns_setting_set('ceremony_venue', mb_substr(trim((string) ($c['venue'] ?? '')), 0, 200));
    ns_setting_set('ceremony_description', mb_substr(trim((string) ($c['description'] ?? '')), 0, 600));
    $link = trim((string) ($c['link'] ?? ''));
    if ($link !== '' && !preg_match('#^https?://#i', $link)) {
        $link = 'https://' . $link;
    }
    ns_setting_set('ceremony_link', mb_substr($link, 0, 300));
    return ns_award_ceremony();
}

/* ==================== Our Partners page (dynamic directory) ==================== */

/** Self-healing schema for the partners directory + its editable page content. */
function partners_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS partners (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(160) NOT NULL,
            logo_url VARCHAR(400) DEFAULT NULL,
            partner_type VARCHAR(60) DEFAULT NULL,
            industry VARCHAR(60) DEFAULT NULL,
            borough VARCHAR(60) DEFAULT NULL,
            county VARCHAR(60) DEFAULT NULL,
            location VARCHAR(120) DEFAULT NULL,
            partner_since VARCHAR(12) DEFAULT NULL,
            website VARCHAR(300) DEFAULT NULL,
            blurb TEXT DEFAULT NULL,
            is_featured TINYINT(1) NOT NULL DEFAULT 0,
            is_media_partner TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('draft','published') NOT NULL DEFAULT 'published',
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_partners_status (status, sort_order)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS partner_settings (
            setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value TEXT DEFAULT NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    /* Dec 2026 partnerships brief: every record is categorised, carries an approval state
       and private notes. Added by guarded ALTER so installs that already ran the CREATE above
       pick the columns up (the CREATE is only ever executed once per database). */
    $newCols = [
        'category'          => "VARCHAR(20) NOT NULL DEFAULT 'community'",   // featured | community | technology | affiliated | internal
        'initiative'        => 'VARCHAR(200) DEFAULT NULL',
        'initiative_status' => 'VARCHAR(12) DEFAULT NULL',                    // completed | planned
        'affiliated_entity' => 'VARCHAR(160) DEFAULT NULL',
        'end_date'          => 'VARCHAR(12) DEFAULT NULL',                    // year; a past one marks the card historical
        'approval_status'   => "ENUM('pending','approved') NOT NULL DEFAULT 'pending'",
        'internal_notes'    => 'TEXT DEFAULT NULL',                           // verification evidence — never public
    ];
    try {
        $have = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'partners'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($newCols as $col => $def) {
            if (!in_array($col, $have, true)) $pdo->exec("ALTER TABLE partners ADD COLUMN `$col` $def");
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('partners columns: ' . $e->getMessage());
    }
    /* One sponsor card, many events: each event a sponsor took part in is a row here, so the
       same organization is never entered twice. Deleted explicitly with the partner (see
       partner_events_delete). */
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS partner_events (
            id INT AUTO_INCREMENT PRIMARY KEY,
            partner_id INT NOT NULL,
            title VARCHAR(200) NOT NULL,
            event_date VARCHAR(12) DEFAULT NULL,
            role VARCHAR(120) DEFAULT NULL,
            status VARCHAR(12) DEFAULT NULL,
            sort_order INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_partner_events_partner (partner_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
    partner_seed_defaults();
}

/** A year ("2026") or a full date ("2026-11-22", also typed as 2026/11/22) -> canonical form, else null. */
function partner_event_date($v): ?string
{
    $v = trim((string) $v);
    if (preg_match('/^(\d{4})$/', $v)) return $v;
    if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    }
    return null;
}

/** Events for the given partner ids, grouped by partner id. Newest first; undated last. */
function partner_events_for(array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $i): bool => $i > 0)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare(
        "SELECT id, partner_id, title, event_date, role, status FROM partner_events
         WHERE partner_id IN ($in)
         ORDER BY (event_date IS NULL OR event_date = '') ASC, event_date DESC, id ASC"
    );
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $pid = (int) $r['partner_id'];
        $out[$pid][] = [
            'id' => (int) $r['id'],
            'title' => (string) $r['title'],
            'event_date' => $r['event_date'] !== null && $r['event_date'] !== '' ? (string) $r['event_date'] : null,
            'role' => $r['role'] !== null && $r['role'] !== '' ? (string) $r['role'] : null,
            'status' => $r['status'] ?: null,
        ];
    }
    return $out;
}

/** Bound + validate events from an admin request body. A date is a year or a full YYYY-MM-DD. */
function partner_events_normalize($list): array
{
    $out = [];
    foreach (is_array($list) ? $list : [] as $e) {
        if (!is_array($e)) continue;
        $title = mb_substr(trim((string) ($e['title'] ?? '')), 0, 200);
        if ($title === '') continue;
        $date = partner_event_date($e['event_date'] ?? '') ?? '';
        $st = (string) ($e['status'] ?? '');
        $out[] = [
            'title' => $title,
            'event_date' => $date !== '' ? $date : null,
            'role' => mb_substr(trim((string) ($e['role'] ?? '')), 0, 120) ?: null,
            'status' => in_array($st, ['completed', 'planned'], true) ? $st : null,
        ];
        if (count($out) >= 40) break;
    }
    return $out;
}

/** Replace a partner's events with the submitted list (the admin form always sends the full list). */
function partner_events_save(int $partnerId, array $events): void
{
    $pdo = db();
    $pdo->prepare('DELETE FROM partner_events WHERE partner_id = ?')->execute([$partnerId]);
    $ins = $pdo->prepare('INSERT INTO partner_events (partner_id, title, event_date, role, status, sort_order) VALUES (?,?,?,?,?,?)');
    foreach ($events as $i => $e) {
        $ins->execute([$partnerId, $e['title'], $e['event_date'], $e['role'], $e['status'], $i]);
    }
}

function partner_events_delete(array $partnerIds): void
{
    $ids = array_values(array_filter(array_map('intval', $partnerIds), static fn(int $i): bool => $i > 0));
    if (!$ids) return;
    $in = implode(',', array_fill(0, count($ids), '?'));
    db()->prepare("DELETE FROM partner_events WHERE partner_id IN ($in)")->execute($ids);
}

/** One-time move of the old single "initiative" line on each partner into its events list, so
 *  nothing already entered is lost. Recorded in app_meta; the old columns are then cleared. */
function partner_events_migrate(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_meta (meta_key VARCHAR(64) NOT NULL PRIMARY KEY, meta_value VARCHAR(255) DEFAULT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = $pdo->query("SELECT meta_value FROM app_meta WHERE meta_key = 'partner_events_20261211' LIMIT 1")->fetchColumn();
    if ($done) return;
    $rows = $pdo->query("SELECT id, initiative, initiative_status, partner_since, end_date FROM partners WHERE initiative IS NOT NULL AND initiative <> ''")->fetchAll();
    $ins = $pdo->prepare('INSERT INTO partner_events (partner_id, title, event_date, role, status, sort_order) VALUES (?,?,?,?,?,0)');
    $clear = $pdo->prepare('UPDATE partners SET initiative = NULL, initiative_status = NULL WHERE id = ?');
    foreach ($rows as $r) {
        $d = partner_event_date($r['end_date'] ?: $r['partner_since']);
        $ins->execute([(int) $r['id'], mb_substr((string) $r['initiative'], 0, 200), $d, null, $r['initiative_status'] ?: null]);
        $clear->execute([(int) $r['id']]);
    }
    $pdo->exec("INSERT INTO app_meta (meta_key, meta_value) VALUES ('partner_events_20261211', '1') ON DUPLICATE KEY UPDATE meta_value = '1'");
}

function partner_setting_get(string $key, string $default = ''): string
{
    $stmt = db()->prepare('SELECT setting_value FROM partner_settings WHERE setting_key = ? LIMIT 1');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    return $v === false || $v === null ? $default : (string) $v;
}
function partner_setting_set(string $key, string $value): void
{
    db()->prepare('INSERT INTO partner_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()')
        ->execute([$key, $value]);
}

/* The wording supplied in the Dec 2026 partnerships brief. One source for the migration, a
   fresh install, and the fallback when an admin blanks a field. */
function partner_copy_defaults(): array
{
    return [
        'hero_headline' => 'Powerful Partnerships. Meaningful Impact.',
        'hero_subtext' => 'Connecting businesses, institutions and communities to create opportunities, advance innovation and make a lasting difference.',
        'intro_heading' => 'Partnerships & Strategic Collaborations',
        'intro_text' => "I believe meaningful progress happens when the right people and organizations work together. Throughout my entrepreneurial journey, I have collaborated with businesses, community organizations, educational institutions and corporate sponsors to advance technological innovation, entrepreneurship and community empowerment.\n\n"
            . "Through TREND CATCH NETWORK INC., TrendCatch Gives Back Inc. and my personal initiatives, I continue to develop opportunities that connect commercial success with meaningful community impact. This page recognizes organizations that have contributed to our initiatives, participated in our programs or helped bring our vision to life.",
        'quote_text' => 'Partnership is not simply about placing a logo on a website. It is about what we accomplish together.',
        'quote_author' => 'Frantz Coutard',
        'cta_title' => 'Become a Partner',
        'cta_text' => 'We welcome opportunities to collaborate with organizations that share our commitment to innovation, entrepreneurship, education and community development. Together, we can build solutions, create opportunities and strengthen the communities we serve.',
        'cta_button_label' => 'Explore Partnership Opportunities',
        'cta_button_link' => '/contact',
    ];
}

/** Impact figures from the brief. Every one starts UNAPPROVED: the brief says to reconcile
 *  them against registration, distribution and financial records before public use. */
function partner_impact_defaults(): array
{
    return [
        ['value' => '500', 'label' => 'Thanksgiving turkeys distributed', 'status' => 'completed', 'as_of' => 'November 2026', 'approved' => false,
         'internal_note' => 'From prior campaign reporting. Reconcile against distribution records before approving.'],
        ['value' => '$19,000', 'label' => 'Campaign funding', 'status' => '', 'as_of' => '', 'approved' => false,
         'internal_note' => 'Internal review. Publish ONLY if Frantz approves a financial disclosure.'],
        ['value' => '4', 'label' => 'Distribution partners', 'status' => 'completed', 'as_of' => 'Thanksgiving 2026', 'approved' => false,
         'internal_note' => 'Three churches and the restaurant. Confirm each one actually took part.'],
        ['value' => '256', 'label' => 'Reservations', 'status' => 'completed', 'as_of' => 'Thanksgiving 2026', 'approved' => false,
         'internal_note' => 'Reservations, NOT recipients. Keep the label distinct from people served.'],
        ['value' => '500', 'label' => 'Christmas toys', 'status' => 'planned', 'as_of' => 'December 23, 2026', 'approved' => false,
         'internal_note' => 'Planned only. Flip to completed after the event, never before.'],
    ];
}

/** Candidate relationship records from the brief. Seeded PENDING: nothing here is public until
 *  the owner approves it. Columns: name, category, designation, initiative, initiative_status,
 *  since, affiliated_entity, website, blurb, internal_notes. */
function partner_brief_rows(): array
{
    $confirm = 'Exact name and participation to confirm with Frantz before approving.';
    return [
        ['Elliot Ifraimoff & Associates, P.C.', 'featured', 'Corporate & Community Impact Sponsor', '', '', '2026', '', '', '', 'Identify the specific 2026 giveaway supported, confirm legal name and logo permission.'],
        ['Queens Public Library – South Hollis', 'featured', 'Community Event Host', '500 Toys & 500 Smiles toy giveaway, December 23, 2026', 'planned', '2026', '', '', '', 'Planned event: do not describe as completed. Event-specific role only, not a continuing relationship.'],
        ['Tabernacle of Glory – New York Campus', 'community', 'Community Distribution Partner', 'Thanksgiving 2026 turkey distribution', 'completed', '2026', '', '', '', $confirm],
        ['Église de Dieu Unissons-Nous', 'community', 'Community Distribution Partner', 'Thanksgiving 2026 turkey distribution', 'completed', '2026', '', '', '', $confirm],
        ['Abundant Life Church', 'community', 'Community Distribution Partner', 'Thanksgiving 2026 turkey distribution', 'completed', '2026', '', '', '', $confirm],
        ['Good Taste Restaurant', 'community', 'Local Business & Community Partner', 'Thanksgiving 2026 turkey distribution', 'completed', '2026', '', '', '', 'Also listed as a Digital Signage Client below. Keep the two roles separate.'],
        ['PS48Q', 'technology', 'Educational Technology Collaboration', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['C-Town Supermarket – Queens Village', 'technology', 'Retail Technology Client', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['Good Taste Restaurant', 'technology', 'Digital Signage Client', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['La P\'tite Baguette', 'technology', 'Digital Signage Client', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['Valencia Fitness', 'technology', 'Technology Client', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['Flatlands Bakery', 'technology', 'Digital Signage Client', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['Smiley Tax Service', 'technology', 'Technology Client', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['Elegance on Varet', 'technology', 'Digital Signage Client', '', '', '', '', '', '', 'Check current status and get permission to use the name and logo.'],
        ['Ridgewood Savings Bank', 'internal', 'Business Banking Relationship', '', '', '', '', '', '', 'INTERNAL REFERENCE ONLY. Never public unless Frantz approves public use. Not a sponsor.'],
        ['TREND CATCH NETWORK INC.', 'affiliated', 'Founder-led technology company', '', '', '', '', 'https://trendcatchnetwork.com', 'Founder-led technology, innovation, advertising and community outreach.', 'Founder-affiliated: shown in its own section, never as an independent endorsement.'],
        ['TrendCatch Gives Back Inc.', 'affiliated', 'Affiliated nonprofit', '', '', '', '', '', 'Affiliated nonprofit focused on community empowerment, charitable initiatives and youth development.', 'Founder-affiliated: shown in its own section, never as an independent endorsement.'],
    ];
}

/** Names the old seed put on the public page with no agreement behind them (brief section 04). */
function partner_unverified_names(): array
{
    return ['JPMorganChase', 'JPMorgan Chase', 'EmblemHealth', 'Montefiore', 'Verizon', 'Con Edison', 'Wells Fargo', 'PIX11', '1010 WINS',
        'amNewYork', 'Schneps Media', 'BronxNet', 'Yonkers Public Schools', 'Google', 'Westchester County Government', 'Barclays Center'];
}

/** One-time application of the Dec 2026 partnerships brief. Idempotent; recorded in app_meta. */
function partner_apply_brief(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_meta (meta_key VARCHAR(64) NOT NULL PRIMARY KEY, meta_value VARCHAR(255) DEFAULT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = $pdo->query("SELECT meta_value FROM app_meta WHERE meta_key = 'partner_brief_20261207' LIMIT 1")->fetchColumn();
    if ($done) return;

    // 1) Unverified sponsors: an untouched seed row (no logo) is deleted outright; one an admin
    //    already worked on (has a logo) is quarantined: hidden, pending, internal, dates dropped.
    $names = partner_unverified_names();
    $in = implode(',', array_fill(0, count($names), '?'));
    $pdo->prepare("DELETE FROM partners WHERE name IN ($in) AND (logo_url IS NULL OR logo_url = '')")->execute($names);
    $pdo->prepare(
        "UPDATE partners SET status = 'draft', approval_status = 'pending', category = 'internal', is_featured = 0, partner_since = NULL,
                internal_notes = CONCAT(COALESCE(internal_notes, ''), ' [Quarantined Dec 2026: unverified claim, no agreement or publication approval on file.]')
         WHERE name IN ($in)"
    )->execute($names);

    // 2) The brief's candidate records, pending approval. Skip any already present.
    $exists = $pdo->prepare('SELECT COUNT(*) FROM partners WHERE name = ? AND category = ?');
    $ins = $pdo->prepare(
        "INSERT INTO partners (name, category, partner_type, initiative, initiative_status, partner_since, affiliated_entity, website, blurb, internal_notes, approval_status, status, sort_order)
         VALUES (?,?,?,?,?,?,?,?,?,?, 'pending', 'published', ?)"
    );
    foreach (partner_brief_rows() as $i => $r) {
        $exists->execute([$r[0], $r[1]]);
        if ((int) $exists->fetchColumn() > 0) continue;
        $ins->execute([mb_substr($r[0], 0, 160), $r[1], mb_substr($r[2], 0, 60), mb_substr($r[3], 0, 200) ?: null, $r[4] ?: null, $r[5] ?: null, $r[6] ?: null, $r[7] ?: null, $r[8] ?: null, $r[9] ?: null, $i]);
    }

    // 3) Page copy from the brief, impact figures (unapproved), and the unsupported counters gone.
    foreach (partner_copy_defaults() as $k => $v) partner_setting_set($k, $v);
    partner_setting_set('impact_json', json_encode(partner_impact_defaults(), JSON_UNESCAPED_UNICODE));
    $pdo->exec("DELETE FROM partner_settings WHERE setting_key IN ('stats_json', 'hero_title', 'hero_subtitle', 'hero_tagline')");

    $pdo->exec("INSERT INTO app_meta (meta_key, meta_value) VALUES ('partner_brief_20261207', '1') ON DUPLICATE KEY UPDATE meta_value = '1'");
}

/** Brief migration entry point; a failure must never break the page, so it is contained. */
function partner_seed_defaults(): void
{
    try {
        partner_apply_brief();
        partner_events_migrate();
    } catch (Throwable $e) {
        if (app_debug()) error_log('partner brief migration: ' . $e->getMessage());
    }
}

/** Impact figure normalised from stored or submitted data. */
function partner_impact_item(array $i): array
{
    $status = (string) ($i['status'] ?? '');
    return [
        'value' => mb_substr(trim((string) ($i['value'] ?? '')), 0, 40),
        'label' => mb_substr(trim((string) ($i['label'] ?? '')), 0, 80),
        'status' => in_array($status, ['completed', 'planned'], true) ? $status : '',
        'as_of' => mb_substr(trim((string) ($i['as_of'] ?? '')), 0, 40),
        'approved' => !empty($i['approved']),
        'internal_note' => mb_substr(trim((string) ($i['internal_note'] ?? '')), 0, 300),
    ];
}

/** Editable page content. Public callers get only approved impact figures and no private notes. */
function partner_page_payload(bool $admin = false): array
{
    $d = partner_copy_defaults();
    $get = static function (string $k) use ($d): string {
        $v = trim(partner_setting_get($k, ''));
        return $v !== '' ? $v : $d[$k];
    };
    $text = $get('intro_text');
    $paras = array_values(array_filter(array_map('trim', preg_split('/\R{2,}/', $text) ?: [])));
    $stored = json_decode(partner_setting_get('impact_json', '[]'), true);
    $impact = [];
    foreach (is_array($stored) ? $stored : [] as $i) {
        if (!is_array($i)) continue;
        $item = partner_impact_item($i);
        if ($item['value'] === '' && $item['label'] === '') continue;
        if (!$admin) {
            if (!$item['approved']) continue;
            unset($item['approved'], $item['internal_note']);
        }
        $impact[] = $item;
    }
    return [
        'hero' => ['headline' => $get('hero_headline'), 'subtext' => $get('hero_subtext'), 'image' => partner_setting_get('hero_image', '')],
        'intro' => ['heading' => $get('intro_heading'), 'text' => $text, 'paragraphs' => $paras, 'quote' => $get('quote_text'), 'quote_author' => $get('quote_author')],
        'impact' => $impact,
        'cta' => ['title' => $get('cta_title'), 'text' => $get('cta_text'), 'button_label' => $get('cta_button_label'), 'button_link' => $get('cta_button_link')],
    ];
}

/** Persist page content from an admin payload; returns the fresh admin payload. */
function partner_page_save(array $b): array
{
    $lim = static fn($v, int $n): string => mb_substr(trim((string) $v), 0, $n);
    partner_setting_set('hero_headline', $lim($b['hero']['headline'] ?? '', 160));
    partner_setting_set('hero_subtext', $lim($b['hero']['subtext'] ?? '', 400));
    partner_setting_set('hero_image', $lim($b['hero']['image'] ?? '', 400));
    partner_setting_set('intro_heading', $lim($b['intro']['heading'] ?? '', 160));
    partner_setting_set('intro_text', $lim($b['intro']['text'] ?? '', 3000));
    partner_setting_set('quote_text', $lim($b['intro']['quote'] ?? '', 400));
    partner_setting_set('quote_author', $lim($b['intro']['quote_author'] ?? '', 80));
    $impact = [];
    foreach ((array) ($b['impact'] ?? []) as $i) {
        if (!is_array($i)) continue;
        $item = partner_impact_item($i);
        if ($item['value'] !== '' || $item['label'] !== '') $impact[] = $item;
        if (count($impact) >= 8) break;
    }
    partner_setting_set('impact_json', json_encode($impact, JSON_UNESCAPED_UNICODE));
    partner_setting_set('cta_title', $lim($b['cta']['title'] ?? '', 120));
    partner_setting_set('cta_text', $lim($b['cta']['text'] ?? '', 500));
    partner_setting_set('cta_button_label', $lim($b['cta']['button_label'] ?? '', 60));
    $link = $lim($b['cta']['button_link'] ?? '', 300);
    // Only a site path or an http(s) URL: never a javascript: or data: link on a public button.
    if ($link !== '' && !preg_match('#^(/|https?://)#i', $link)) $link = '/contact';
    partner_setting_set('cta_button_link', $link);
    return partner_page_payload(true);
}

/** Live partner rows pulled from the sponsor & ecosystem dashboards: any
 *  approved partner / sponsor / founding sponsor that has uploaded a logo shows
 *  up on the public /partner page automatically (no admin re-entry needed).
 *  Shaped exactly like a `partners` table row so the page renders them the same. */
function partner_dynamic_rows(): array
{
    $out = [];
    // 1) Founding / published sponsors (sponsor_applications) — the flagship tier.
    try {
        $rows = db()->query(
            "SELECT id, organization_name, website, logo_url, company_bio, public_description,
                    sponsorship_level_name, created_at
             FROM sponsor_applications
             WHERE approval_status = 'published' AND logo_url IS NOT NULL AND logo_url <> ''"
        )->fetchAll();
        foreach ($rows as $r) {
            $out[] = [
                'id' => 900000 + (int) $r['id'],
                'name' => (string) $r['organization_name'],
                'logo_url' => $r['logo_url'],
                'partner_type' => 'Founding Sponsor',
                'industry' => $r['sponsorship_level_name'] ?: null,
                'borough' => null, 'county' => null, 'location' => null,
                'partner_since' => $r['created_at'] ? substr((string) $r['created_at'], 0, 4) : null,
                'website' => $r['website'] ?: null,
                'blurb' => (trim((string) ($r['public_description'] ?? '')) ?: trim((string) ($r['company_bio'] ?? ''))) ?: null,
                'is_featured' => 1,
                'is_media_partner' => 0,
                'sort_order' => 0,
                'source' => 'founding_sponsor', 'category' => 'featured',
            ];
        }
    } catch (Throwable $e) { if (app_debug()) error_log('partner_dynamic founding: ' . $e->getMessage()); }

    // 2) Approved ecosystem partner / sponsor accounts that have uploaded a logo.
    try {
        ecosystem_ensure_schema();
        // Admin must have both approved the account AND toggled it public (public_listed).
        $rows = db()->query(
            "SELECT e.id, e.role, e.org_name, e.website, e.about, e.details
             FROM ecosystem_accounts e JOIN users u ON u.id = e.user_id
             WHERE e.role IN ('partner','sponsor') AND u.approval_status = 'approved' AND e.public_listed = 1"
        )->fetchAll();
        foreach ($rows as $r) {
            $d = json_decode((string) ($r['details'] ?? ''), true);
            $logo = is_array($d) ? trim((string) ($d['logo_url'] ?? '')) : '';
            if ($logo === '') continue;                          // only show once they have a logo
            $isSponsor = $r['role'] === 'sponsor';
            // Admin can override the public type; else use the account's own, else a default.
            $type = is_array($d) && trim((string) ($d['public_type'] ?? '')) !== ''
                ? trim((string) $d['public_type'])
                : ($isSponsor
                    ? 'Sponsor'
                    : (is_array($d) && trim((string) ($d['partner_type'] ?? '')) !== '' ? trim((string) $d['partner_type']) : 'Partner'));
            $featured = is_array($d) && !empty($d['public_featured']) ? 1 : 0;
            $out[] = [
                'id' => 800000 + (int) $r['id'],
                'name' => (string) $r['org_name'],
                'logo_url' => $logo,
                'partner_type' => $type,
                'industry' => $isSponsor && is_array($d) ? (trim((string) ($d['recognition_level'] ?? '')) ?: null) : null,
                'borough' => null, 'county' => null, 'location' => null,
                'partner_since' => null,
                'website' => $r['website'] ?: null,
                'blurb' => trim((string) ($r['about'] ?? '')) ?: null,
                'is_featured' => $featured,
                'is_media_partner' => 0,
                'sort_order' => $featured ? 1 : 5,
                'source' => $isSponsor ? 'sponsor' : 'partner', 'category' => $isSponsor ? 'featured' : 'community',
            ];
        }
    } catch (Throwable $e) { if (app_debug()) error_log('partner_dynamic ecosystem: ' . $e->getMessage()); }

    return $out;
}

/** Public payload: ONLY approved, published, non-internal records (admin-curated) plus live
 *  sponsor/partner dashboard profiles the admin has explicitly published. Private fields
 *  (internal_notes, approval_status) are never selected. */
function partner_public_payload(): array
{
    $adminRows = db()->query(
        "SELECT id, name, logo_url, category, partner_type, initiative, initiative_status, affiliated_entity, industry, location,
                partner_since, end_date, website, blurb, is_featured, is_media_partner, sort_order
         FROM partners
         WHERE status = 'published' AND approval_status = 'approved' AND category <> 'internal'"
    )->fetchAll();
    $today = site_today();
    $eventsBy = partner_events_for(array_column($adminRows, 'id'));
    foreach ($adminRows as &$ar) {
        $ar['source'] = 'admin';
        $ar['events'] = $eventsBy[(int) $ar['id']] ?? [];
        $end = trim((string) ($ar['end_date'] ?? ''));
        // A year ends with that year; a full date ends on that date. Past either, the card is historical.
        $ar['is_historical'] = $end !== '' && (preg_match('/^\d{4}$/', $end) ? $end < substr($today, 0, 4) : $end < $today) ? 1 : 0;
        // A sponsor with an event still to come is current, whatever end date was typed.
        foreach ($ar['events'] as $ev) { if (($ev['status'] ?? '') === 'planned') { $ar['is_historical'] = 0; break; } }
    }
    unset($ar);

    // Dashboard profiles never replace an admin-curated record of the same name.
    $rows = $adminRows;
    $seen = [];
    foreach ($adminRows as $r) { $seen[mb_strtolower(trim((string) $r['name']))] = true; }
    foreach (partner_dynamic_rows() as $r) {
        $key = mb_strtolower(trim((string) $r['name']));
        if ($key === '' || isset($seen[$key])) continue;
        $seen[$key] = true;
        $rows[] = $r;
    }
    usort($rows, static function (array $a, array $b): int {
        return ((int) ($a['is_historical'] ?? 0) <=> (int) ($b['is_historical'] ?? 0))
            ?: ((int) ($a['sort_order'] ?? 0) <=> (int) ($b['sort_order'] ?? 0))
            ?: strcasecmp((string) $a['name'], (string) $b['name']);
    });
    return ['page' => partner_page_payload(false), 'partners' => $rows];
}

/** Normalize + bound a partner record from an admin request body. */
function partner_values_from_body(array $b): array
{
    $link = trim((string) ($b['website'] ?? ''));
    if ($link !== '' && !preg_match('#^https?://#i', $link)) {
        $link = 'https://' . $link;
    }
    $cat = (string) ($b['category'] ?? 'community');
    $ist = (string) ($b['initiative_status'] ?? '');
    return [
        'name' => mb_substr(trim((string) ($b['name'] ?? '')), 0, 160),
        'logo_url' => mb_substr(trim((string) ($b['logo_url'] ?? '')), 0, 400) ?: null,
        'category' => in_array($cat, ['featured', 'community', 'technology', 'affiliated', 'internal'], true) ? $cat : 'community',
        'partner_type' => mb_substr(trim((string) ($b['partner_type'] ?? '')), 0, 60) ?: null,
        'initiative' => mb_substr(trim((string) ($b['initiative'] ?? '')), 0, 200) ?: null,
        'initiative_status' => in_array($ist, ['completed', 'planned'], true) ? $ist : null,
        'affiliated_entity' => mb_substr(trim((string) ($b['affiliated_entity'] ?? '')), 0, 160) ?: null,
        'industry' => mb_substr(trim((string) ($b['industry'] ?? '')), 0, 60) ?: null,
        'borough' => mb_substr(trim((string) ($b['borough'] ?? '')), 0, 60) ?: null,
        'county' => mb_substr(trim((string) ($b['county'] ?? '')), 0, 60) ?: null,
        'location' => mb_substr(trim((string) ($b['location'] ?? '')), 0, 120) ?: null,
        'partner_since' => mb_substr(trim((string) ($b['partner_since'] ?? '')), 0, 12) ?: null,
        'end_date' => mb_substr(trim((string) ($b['end_date'] ?? '')), 0, 12) ?: null,
        'website' => mb_substr($link, 0, 300) ?: null,
        'blurb' => mb_substr(trim((string) ($b['blurb'] ?? '')), 0, 2000) ?: null,
        'internal_notes' => mb_substr(trim((string) ($b['internal_notes'] ?? '')), 0, 4000) ?: null,
        'is_featured' => !empty($b['is_featured']) ? 1 : 0,
        'is_media_partner' => !empty($b['is_media_partner']) ? 1 : 0,
        'approval_status' => (($b['approval_status'] ?? 'pending') === 'approved') ? 'approved' : 'pending',
        'status' => (($b['status'] ?? 'published') === 'draft') ? 'draft' : 'published',
        'sort_order' => (int) ($b['sort_order'] ?? 0),
    ];
}

/* ==================== Business dashboard (ecosystem role) ==================== */

/**
 * Widen the users.role ENUM so the ecosystem roles (business, sponsor, partner,
 * media, volunteer) can be stored. Self-healing + guarded so the ALTER runs at
 * most once per request and is skipped entirely once the column already lists
 * the new values.
 */
function roles_ensure_enum(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        $col = db()->query(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role' LIMIT 1"
        )->fetchColumn();
        // Re-run the ALTER whenever a newer role is missing (keyed on the latest
        // role added — 'fellow') so existing databases pick up new roles.
        if (is_string($col) && (stripos($col, "'business'") === false || stripos($col, "'fellow'") === false)) {
            db()->exec(
                "ALTER TABLE users MODIFY role
                 ENUM('member','vip','editor','admin','super_admin','student','parent','school','teacher','judge','business','sponsor','partner','media','volunteer','fellow')
                 NOT NULL DEFAULT 'member'"
            );
        }
        $ready = true;
    } catch (Throwable $e) {
        if (app_debug()) error_log('roles_ensure_enum failed: ' . $e->getMessage());
    }
}

/** Require a signed-in business account (admins allowed for support). */
function require_business(): array
{
    $u = require_login();
    if (!in_array($u['role'], ['business', 'admin', 'super_admin'], true)) {
        json(['error' => 'Business account required.'], 403);
    }
    return $u;
}

/** Self-healing schema for business accounts, their opportunity requests, and the interview link column. */
function business_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS business_accounts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL UNIQUE,
            business_name VARCHAR(160) NOT NULL,
            category VARCHAR(80) DEFAULT NULL,
            borough VARCHAR(60) DEFAULT NULL,
            contact_name VARCHAR(120) DEFAULT NULL,
            contact_phone VARCHAR(40) DEFAULT NULL,
            website VARCHAR(255) DEFAULT NULL,
            about TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_business_name (business_name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    // Opportunity requests a business raises (implementation help / contact school /
    // internship-hiring / volunteer). They are NOT ratings — the business cannot score
    // students. Every request goes to the Admin for review + consent handling.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS business_requests (
            id INT AUTO_INCREMENT PRIMARY KEY,
            business_user_id INT NOT NULL,
            request_type VARCHAR(24) NOT NULL,
            submission_id INT DEFAULT NULL,
            student_id INT DEFAULT NULL,
            student_name VARCHAR(120) DEFAULT NULL,
            school_name VARCHAR(180) DEFAULT NULL,
            message TEXT DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            admin_note TEXT DEFAULT NULL,
            reviewed_by_user_id INT DEFAULT NULL,
            reviewed_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_breq_biz (business_user_id),
            INDEX idx_breq_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    // Self-heal extra columns on the interview table:
    //  - business_user_id : explicit admin link (name/phone/website mismatch fallback)
    //  - business_website : the business URL the student recorded (used for matching)
    $addCol = static function (string $col, string $def) use ($pdo): void {
        try {
            $has = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'new_school_business_interviews'
                   AND COLUMN_NAME = " . $pdo->quote($col)
            )->fetchColumn();
            if ((int) $has === 0) {
                $pdo->exec("ALTER TABLE new_school_business_interviews ADD COLUMN $col $def");
            }
        } catch (Throwable $e) {
            if (app_debug()) error_log("business interview column $col: " . $e->getMessage());
        }
    };
    $addCol('business_user_id', 'INT DEFAULT NULL');
    $addCol('business_website', 'VARCHAR(255) DEFAULT NULL');
    // Self-heal new business-profile columns: EIN (for authorization), manager
    // contact, and availability (which days + hours the owner is reachable).
    $addColBiz = static function (string $col, string $def) use ($pdo): void {
        try {
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_accounts' AND COLUMN_NAME = " . $pdo->quote($col))->fetchColumn();
            if ((int) $has === 0) $pdo->exec("ALTER TABLE business_accounts ADD COLUMN $col $def");
        } catch (Throwable $e) { if (app_debug()) error_log("business_accounts column $col: " . $e->getMessage()); }
    };
    $addColBiz('ein', 'VARCHAR(30) DEFAULT NULL');
    $addColBiz('manager_name', 'VARCHAR(120) DEFAULT NULL');
    $addColBiz('manager_phone', 'VARCHAR(40) DEFAULT NULL');
    $addColBiz('manager_email', 'VARCHAR(120) DEFAULT NULL');
    $addColBiz('available_days', 'VARCHAR(120) DEFAULT NULL');
    $addColBiz('available_from', 'VARCHAR(20) DEFAULT NULL');
    $addColBiz('available_to', 'VARCHAR(20) DEFAULT NULL');
    // Job-offer consent chain (internship/hiring): once admin approves the offer it
    // goes to the student, then the parent. pending | accepted | declined.
    $addColReq = static function (string $col, string $def) use ($pdo): void {
        try {
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_requests' AND COLUMN_NAME = " . $pdo->quote($col))->fetchColumn();
            if ((int) $has === 0) $pdo->exec("ALTER TABLE business_requests ADD COLUMN $col $def");
        } catch (Throwable $e) { if (app_debug()) error_log("business_requests column $col: " . $e->getMessage()); }
    };
    $addColReq('student_consent', "VARCHAR(12) NOT NULL DEFAULT 'pending'");
    $addColReq('parent_consent', "VARCHAR(12) NOT NULL DEFAULT 'pending'");
    // Rich internship-offer detail (job-portal style) + rejection reason.
    $addColReq('job_title', 'VARCHAR(160) DEFAULT NULL');
    $addColReq('location', 'VARCHAR(160) DEFAULT NULL');
    $addColReq('duration', 'VARCHAR(80) DEFAULT NULL');
    $addColReq('stipend', 'VARCHAR(80) DEFAULT NULL');
    $addColReq('working_hours', 'VARCHAR(120) DEFAULT NULL');
    $addColReq('skills', 'VARCHAR(400) DEFAULT NULL');
    $addColReq('decline_reason', 'TEXT DEFAULT NULL');
    $addColReq('declined_by', "VARCHAR(12) DEFAULT NULL");
    // Résumé the student attaches when accepting an internship offer (shared to the business once confirmed).
    $addColReq('resume_url', 'VARCHAR(255) DEFAULT NULL');
    // Direct student ⇄ business chat (with admin oversight) once an offer is confirmed.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS business_offer_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id INT NOT NULL,
            sender_role ENUM('student','business','admin') NOT NULL,
            sender_user_id INT DEFAULT NULL,
            body TEXT NOT NULL,
            read_by_student TINYINT(1) NOT NULL DEFAULT 0,
            read_by_business TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_bom_req (request_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    // Optional file/image attachment on a chat message.
    $addColBom = static function (string $col, string $def) use ($pdo): void {
        try {
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_offer_messages' AND COLUMN_NAME = " . $pdo->quote($col))->fetchColumn();
            if ((int) $has === 0) $pdo->exec("ALTER TABLE business_offer_messages ADD COLUMN $col $def");
        } catch (Throwable $e) { if (app_debug()) error_log("business_offer_messages column $col: " . $e->getMessage()); }
    };
    $addColBom('attachment_url', 'VARCHAR(255) DEFAULT NULL');
    // Full audit trail of every step in an offer's lifecycle (the timeline).
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS business_offer_events (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id INT NOT NULL,
            event VARCHAR(32) NOT NULL,
            actor_role VARCHAR(20) NOT NULL,
            actor_label VARCHAR(160) DEFAULT NULL,
            note TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_offer_events_req (request_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $ready = true;
}

/** Append an audit event to an offer's timeline. */
function business_offer_log(int $requestId, string $event, string $actorRole, string $actorLabel = '', string $note = ''): void
{
    try {
        db()->prepare('INSERT INTO business_offer_events (request_id, event, actor_role, actor_label, note) VALUES (?,?,?,?,?)')
            ->execute([$requestId, mb_substr($event, 0, 32), mb_substr($actorRole, 0, 20), mb_substr($actorLabel, 0, 160) ?: null, mb_substr($note, 0, 2000) ?: null]);
    } catch (Throwable $e) { if (app_debug()) error_log('business_offer_log: ' . $e->getMessage()); }
}

/** The timeline (audit events) for one offer, oldest first. */
function business_offer_timeline(int $requestId): array
{
    business_ensure_schema();
    $s = db()->prepare('SELECT event, actor_role, actor_label, note, UNIX_TIMESTAMP(created_at) AS ts FROM business_offer_events WHERE request_id = ? ORDER BY created_at ASC, id ASC');
    $s->execute([$requestId]);
    return array_map(static fn(array $r): array => [
        'event' => (string) $r['event'], 'actor_role' => (string) $r['actor_role'],
        'actor_label' => (string) ($r['actor_label'] ?? ''), 'note' => (string) ($r['note'] ?? ''), 'ts' => (int) $r['ts'],
    ], $s->fetchAll());
}

/**
 * Derive the live stage of an internship offer from its status + consents.
 * Returns key, human label, 0-100 progress, next action, and rejection info —
 * the single source of truth for every stakeholder's status tracker.
 */
function business_offer_stage(array $r): array
{
    $status = (string) ($r['status'] ?? 'pending');
    $sc = (string) ($r['student_consent'] ?? 'pending');
    $pc = (string) ($r['parent_consent'] ?? 'pending');
    $by = (string) ($r['declined_by'] ?? '');
    $reason = (string) ($r['decline_reason'] ?? ($r['admin_note'] ?? ''));
    // Students who are 18+ are legal adults: the parent/guardian is INFORMED of the
    // internship but their consent is NOT required to confirm it. $pr is surfaced to
    // the UI so the rail can show the parent step as "notified" rather than a gate.
    $age = (int) ($r['age'] ?? 0);
    $adult = $age >= 18;
    $pr = !$adult;
    if ($status === 'declined' || $by === 'admin') return ['key' => 'rejected_admin', 'label' => 'Rejected by Admin', 'progress' => 100, 'rejected' => true, 'by' => 'admin', 'reason' => $reason, 'next' => 'No further action.', 'parent_required' => $pr];
    if ($sc === 'declined' || $by === 'student') return ['key' => 'declined_student', 'label' => 'Declined by Student', 'progress' => 100, 'rejected' => true, 'by' => 'student', 'reason' => $reason, 'next' => 'No further action.', 'parent_required' => $pr];
    if (!$adult && ($pc === 'declined' || $by === 'parent')) return ['key' => 'declined_parent', 'label' => 'Parent Consent Declined', 'progress' => 100, 'rejected' => true, 'by' => 'parent', 'reason' => $reason, 'next' => 'No further action.', 'parent_required' => true];
    if ($adult && $sc === 'accepted') return ['key' => 'confirmed', 'label' => 'Internship Confirmed', 'progress' => 100, 'rejected' => false, 'next' => 'The team will coordinate the next steps.', 'parent_required' => false];
    if ($pc === 'accepted') return ['key' => 'confirmed', 'label' => 'Internship Confirmed', 'progress' => 100, 'rejected' => false, 'next' => 'The team will coordinate the next steps.', 'parent_required' => $pr];
    if ($sc === 'accepted') return ['key' => 'awaiting_parent', 'label' => 'Waiting for Parent Consent', 'progress' => 80, 'rejected' => false, 'next' => 'The parent/guardian needs to give consent.', 'parent_required' => true];
    if ($status === 'approved') return ['key' => 'awaiting_student', 'label' => 'Waiting for Student Response', 'progress' => 55, 'rejected' => false, 'next' => 'The student needs to accept the offer.', 'parent_required' => $pr];
    if ($status === 'info_needed') return ['key' => 'info_needed', 'label' => 'Admin Needs Information', 'progress' => 35, 'rejected' => false, 'next' => 'Respond to the admin\'s question.', 'parent_required' => $pr];
    return ['key' => 'awaiting_admin', 'label' => 'Waiting for Admin Approval', 'progress' => 25, 'rejected' => false, 'next' => 'An admin will review your offer.', 'parent_required' => $pr];
}

/** Business account row for a user id (or null). */
function business_account_for_user(int $userId): ?array
{
    business_ensure_schema();
    $stmt = db()->prepare('SELECT * FROM business_accounts WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Normalized business-name key for matching (lowercased, trimmed, collapsed spaces). */
function business_name_key(string $name): string
{
    return preg_replace('/\s+/u', ' ', mb_strtolower(trim($name)));
}

/** Digits-only phone key (drops spaces, dashes, brackets, +) for matching. */
function business_phone_key(string $phone): string
{
    return preg_replace('/\D+/', '', $phone);
}

/** Normalized website key: lowercased host+path without scheme / www / trailing slash. */
function business_url_key(string $url): string
{
    $u = strtolower(trim($url));
    $u = preg_replace('#^https?://#', '', $u);
    $u = preg_replace('#^www\.#', '', $u);
    return rtrim($u, '/');
}

/**
 * The interviews that belong to a business account: explicitly linked rows OR
 * (unlinked rows whose business_name matches by normalized name). Each row is
 * enriched with the student + school and — when the student has SUBMITTED a
 * solution — the solution fields. Draft solutions stay hidden.
 */
function business_matched_interviews(array $account): array
{
    business_ensure_schema();
    $uid = (int) $account['user_id'];
    // An interview belongs to this business if it is explicitly linked (business_user_id),
    // OR — for unlinked interviews — the student-entered name, phone, or website matches
    // this account (all normalized: case/space-insensitive name, digits-only phone,
    // scheme/www/slash-insensitive website). Any one match is enough.
    $key = business_name_key((string) $account['business_name']);
    $phoneKey = business_phone_key((string) ($account['contact_phone'] ?? ''));
    $webKey = business_url_key((string) ($account['website'] ?? ''));
    $stmt = db()->prepare(
        "SELECT bi.id, bi.visit_number, bi.business_name, bi.owner_name, bi.business_category,
                bi.business_address, bi.business_phone, bi.business_website, bi.date_of_visit, bi.main_challenge, bi.student_notes,
                (bi.signature IS NOT NULL AND bi.signature <> '') AS verified,
                s.id AS student_id, s.full_name AS student_name, s.school_name, s.grade_level, s.age,
                sub.id AS submission_id, sub.status AS submission_status,
                sub.problem_identified, sub.proposed_solution, sub.how_it_helps,
                sub.expected_impact, sub.video_url, sub.written_url
         FROM new_school_business_interviews bi
         JOIN new_school_students s ON s.id = bi.student_id
         LEFT JOIN new_school_submissions sub ON sub.student_id = bi.student_id
         WHERE bi.business_user_id = ?
            OR (bi.business_user_id IS NULL AND (
                  LOWER(TRIM(bi.business_name)) = ?
               OR (? <> '' AND REGEXP_REPLACE(COALESCE(bi.business_phone, ''), '[^0-9]', '') = ?)
               OR (? <> '' AND TRIM(TRAILING '/' FROM REGEXP_REPLACE(LOWER(TRIM(COALESCE(bi.business_website, ''))), '^(https?://)?(www[.])?', '')) = ?)
            ))
         ORDER BY bi.date_of_visit DESC, bi.id DESC"
    );
    $stmt->execute([$uid, $key, $phoneKey, $phoneKey, $webKey, $webKey]);

    $submitted = ['submitted', 'approved', 'winner'];
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $hasSolution = $r['submission_id'] && in_array((string) $r['submission_status'], $submitted, true);
        $age = (int) $r['age'];
        $materials = [];
        if ($hasSolution && function_exists('new_school_fetch_materials')) {
            foreach (new_school_fetch_materials((int) $r['student_id']) as $mat) {
                $materials[] = [
                    'label' => ucwords(str_replace('_', ' ', (string) ($mat['material_type'] ?? 'File'))),
                    'url' => (string) ($mat['file_url'] ?? ''),
                ];
            }
        }
        $out[] = [
            'id' => (int) $r['id'],
            'visit_number' => (int) $r['visit_number'],
            'business_name' => $r['business_name'],
            'owner_name' => $r['owner_name'],
            'business_category' => $r['business_category'],
            'business_address' => $r['business_address'],
            'business_phone' => $r['business_phone'],
            'business_website' => $r['business_website'],
            'date_of_visit' => $r['date_of_visit'],
            'main_challenge' => $r['main_challenge'],
            'verified' => (bool) $r['verified'],
            'student_id' => (int) $r['student_id'],
            'student_name' => $r['student_name'],
            'school_name' => $r['school_name'],
            'grade_level' => $r['grade_level'],
            'student_age' => $age,
            // Internship/hiring may only be requested for students aged 16-19 (spec rule).
            'internship_eligible' => $age >= 16 && $age <= 19,
            'solution' => $hasSolution ? [
                'submission_id' => (int) $r['submission_id'],
                'status' => $r['submission_status'],
                'problem_identified' => $r['problem_identified'],
                'proposed_solution' => $r['proposed_solution'],
                'how_it_helps' => $r['how_it_helps'],
                'expected_impact' => $r['expected_impact'],
                'video_url' => $r['video_url'],
                'written_url' => $r['written_url'],
                'materials' => $materials,
            ] : null,
            'solution_pending' => (bool) ($r['submission_id'] && !$hasSolution),
        ];
    }
    return $out;
}

/** The four opportunity-request types a business can raise. */
function business_request_types(): array { return ['implementation', 'contact_school', 'internship', 'volunteer']; }

/** This business's own requests, newest first. */
function business_requests_for_user(int $userId): array
{
    business_ensure_schema();
    $stmt = db()->prepare('SELECT id, request_type, submission_id, student_id, student_name, school_name, message, status, admin_note, UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(reviewed_at) AS reviewed_ts FROM business_requests WHERE business_user_id = ? ORDER BY created_at DESC');
    $stmt->execute([$userId]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'request_type' => $r['request_type'],
        'submission_id' => $r['submission_id'] !== null ? (int) $r['submission_id'] : null,
        'student_id' => $r['student_id'] !== null ? (int) $r['student_id'] : null,
        'student_name' => $r['student_name'],
        'school_name' => $r['school_name'],
        'message' => (string) ($r['message'] ?? ''),
        'status' => $r['status'],
        'admin_note' => (string) ($r['admin_note'] ?? ''),
        'created_ts' => (int) $r['created_ts'],
        'reviewed_ts' => (int) ($r['reviewed_ts'] ?? 0),
    ], $stmt->fetchAll());
}

/**
 * Create an opportunity request. Solution/student-targeted requests must point at
 * one of THIS business's matched interviews; internship/hiring is restricted to
 * students aged 16-19. Nothing is granted here — the request goes to the Admin.
 */
function business_create_request(array $user, array $b): array
{
    business_ensure_schema();
    $account = business_account_for_user((int) $user['id']);
    if (!$account) json(['error' => 'Complete your business profile first.'], 400);
    $type = (string) field($b, 'request_type');
    if (!in_array($type, business_request_types(), true)) json(['error' => 'Unknown request type.'], 422);

    $subId = isset($b['submission_id']) ? (int) $b['submission_id'] : 0;
    $studentId = isset($b['student_id']) ? (int) $b['student_id'] : 0;
    $studentName = null;
    $schoolName = null;

    if (in_array($type, ['implementation', 'internship'], true)) {
        $match = null;
        foreach (business_matched_interviews($account) as $i) {
            if ($type === 'implementation' && $i['solution'] && (int) $i['solution']['submission_id'] === $subId) { $match = $i; break; }
            if ($type === 'internship' && (int) $i['student_id'] === $studentId) { $match = $i; break; }
        }
        if (!$match) json(['error' => 'That student or solution is not linked to your business.'], 403);
        if ($type === 'internship' && empty($match['internship_eligible'])) {
            json(['error' => 'Internship/hiring can only be requested for students aged 16-19.'], 422);
        }
        $studentId = (int) $match['student_id'];
        $subId = $type === 'implementation' ? (int) $match['solution']['submission_id'] : 0;
        $studentName = $match['student_name'];
        $schoolName = $match['school_name'];
    } elseif ($type === 'contact_school') {
        $schoolName = mb_substr(trim((string) field($b, 'school_name')), 0, 180) ?: null;
        if (!$schoolName && $studentId) {
            foreach (business_matched_interviews($account) as $i) {
                if ((int) $i['student_id'] === $studentId) { $schoolName = $i['school_name']; $studentName = $i['student_name']; break; }
            }
        }
    }
    // 'volunteer' needs no target.

    $s = static fn(string $k, int $max): ?string => mb_substr(trim((string) field($b, $k)), 0, $max) ?: null;
    db()->prepare(
        'INSERT INTO business_requests (business_user_id, request_type, submission_id, student_id, student_name, school_name, message, status,
             job_title, location, duration, stipend, working_hours, skills)
         VALUES (?,?,?,?,?,?,?, "pending", ?,?,?,?,?,?)'
    )->execute([
        (int) $user['id'], $type, $subId ?: null, $studentId ?: null, $studentName, $schoolName,
        mb_substr(trim((string) field($b, 'message')), 0, 2000) ?: null,
        $type === 'internship' ? $s('job_title', 160) : null,
        $type === 'internship' ? $s('location', 160) : null,
        $type === 'internship' ? $s('duration', 80) : null,
        $type === 'internship' ? $s('stipend', 80) : null,
        $type === 'internship' ? $s('working_hours', 120) : null,
        $type === 'internship' ? $s('skills', 400) : null,
    ]);
    $newId = (int) db()->lastInsertId();
    business_offer_log($newId, 'created', 'business', (string) $account['business_name'], (string) ($type === 'internship' ? (field($b, 'job_title') ?: 'Internship offer') : $type));
    if (function_exists('notify')) {
        notify('New business request: ' . $type, $account['business_name'] . ' submitted a "' . $type . '" request for admin review.');
    }
    return ['id' => $newId, 'requests' => business_requests_for_user((int) $user['id'])];
}

/** Full dashboard payload for a signed-in business user (access + review + requests; NO rating). */
function business_dashboard_payload(array $user): array
{
    $userId = (int) $user['id'];
    $account = business_account_for_user($userId);
    if (!$account) {
        return ['profile' => null, 'interviews' => [], 'impact' => ['interviews' => 0, 'students' => 0, 'solutions' => 0], 'requests' => []];
    }
    $interviews = business_matched_interviews($account);
    $students = [];
    $solutions = 0;
    foreach ($interviews as $i) {
        $students[$i['student_name'] . '|' . $i['school_name']] = true;
        if ($i['solution']) $solutions++;
    }
    return [
        'profile' => [
            'business_name' => $account['business_name'],
            'category' => $account['category'],
            'borough' => $account['borough'],
            'contact_name' => $account['contact_name'],
            'contact_phone' => $account['contact_phone'],
            'website' => $account['website'],
            'about' => $account['about'],
            'ein' => $account['ein'] ?? null,
            'manager_name' => $account['manager_name'] ?? null,
            'manager_phone' => $account['manager_phone'] ?? null,
            'manager_email' => $account['manager_email'] ?? null,
            'available_days' => $account['available_days'] ?? null,
            'available_from' => $account['available_from'] ?? null,
            'available_to' => $account['available_to'] ?? null,
        ],
        'interviews' => $interviews,
        'impact' => [
            'interviews' => count($interviews),
            'students' => count($students),
            'solutions' => $solutions,
        ],
        'requests' => business_requests_for_user($userId),
        // Admin-issued documents + business-targeted announcements (parity with the
        // ecosystem dashboards) so admin can push docs/updates to businesses too.
        'documents' => ecosystem_documents_for_user($userId),
        'announcements' => ecosystem_announcements_for_role('business'),
    ];
}

/** Admin: all business requests (pending first), with the business name joined in. */
function business_requests_all(): array
{
    business_ensure_schema();
    $rows = db()->query(
        "SELECT r.*, UNIX_TIMESTAMP(r.created_at) AS created_ts, ba.business_name
         FROM business_requests r
         LEFT JOIN business_accounts ba ON ba.user_id = r.business_user_id
         ORDER BY (r.status = 'pending') DESC, r.created_at DESC"
    )->fetchAll();
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'business_user_id' => (int) $r['business_user_id'],
        'business_name' => (string) ($r['business_name'] ?? ('Business #' . $r['business_user_id'])),
        'request_type' => $r['request_type'],
        'student_name' => $r['student_name'],
        'school_name' => $r['school_name'],
        'submission_id' => $r['submission_id'] !== null ? (int) $r['submission_id'] : null,
        'message' => (string) ($r['message'] ?? ''),
        'status' => $r['status'],
        'admin_note' => (string) ($r['admin_note'] ?? ''),
        'student_consent' => (string) ($r['student_consent'] ?? 'pending'),
        'parent_consent' => (string) ($r['parent_consent'] ?? 'pending'),
        'decline_reason' => (string) ($r['decline_reason'] ?? ''),
        'declined_by' => (string) ($r['declined_by'] ?? ''),
        'job_title' => (string) ($r['job_title'] ?? ''), 'location' => (string) ($r['location'] ?? ''),
        'duration' => (string) ($r['duration'] ?? ''), 'stipend' => (string) ($r['stipend'] ?? ''),
        'working_hours' => (string) ($r['working_hours'] ?? ''), 'skills' => (string) ($r['skills'] ?? ''),
        'stage' => business_offer_stage($r),
        'timeline' => (string) $r['request_type'] === 'internship' ? business_offer_timeline((int) $r['id']) : [],
        'created_ts' => (int) $r['created_ts'],
    ], $rows);
}

/** Admin: set a request's status + note. */
function business_request_update(int $id, string $status, string $note, int $adminId): void
{
    business_ensure_schema();
    if (!in_array($status, ['pending', 'approved', 'declined', 'info_needed'], true)) json(['error' => 'Invalid status.'], 422);
    // Rejecting requires a reason (mandatory), so the business owner always learns why.
    if ($status === 'declined' && trim($note) === '') json(['error' => 'A reason is required when declining a request.'], 422);
    if ($status === 'info_needed' && trim($note) === '') json(['error' => 'Please write what information you need from the business.'], 422);
    $own = db()->prepare('SELECT business_user_id, request_type, student_id FROM business_requests WHERE id = ? LIMIT 1');
    $own->execute([$id]);
    $req = $own->fetch();
    $declinedBy = $status === 'declined' ? 'admin' : null;
    db()->prepare('UPDATE business_requests SET status=?, admin_note=?, decline_reason=CASE WHEN ?="declined" THEN ? ELSE decline_reason END, declined_by=?, reviewed_by_user_id=?, reviewed_at=NOW() WHERE id=?')
        ->execute([$status, mb_substr($note, 0, 2000) ?: null, $status, mb_substr($note, 0, 2000) ?: null, $declinedBy, $adminId, $id]);
    if ($req) business_offer_log((int) $id, $status === 'approved' ? 'admin_approved' : ($status === 'declined' ? 'admin_rejected' : 'admin_info'), 'admin', 'Admin', $note);
    // Email the business owner about the decision (Feature E parity with ecosystem).
    if ($req && $status !== 'pending' && function_exists('ecosystem_notify_user')) {
        $label = ['approved' => 'approved', 'declined' => 'declined', 'info_needed' => 'needs more information'][$status] ?? $status;
        $body = "Your \"" . (string) $req['request_type'] . "\" request has been $label by the program team." . ($note !== '' ? "\n\nNote: " . $note : '');
        ecosystem_notify_user((int) $req['business_user_id'], 'Update on your business request', $body);
    }
    // Job-offer consent chain: approving an internship/hiring request sends it to
    // the student for their acceptance (then the parent for consent).
    if ($req && $status === 'approved' && (string) $req['request_type'] === 'internship' && !empty($req['student_id'])) {
        business_offer_notify_student((int) $id);
    }
}

/** Business reply to a "Needs Info" request: append their answer to the message
 *  and return it to the admin queue (status back to pending). Owner-scoped. */
function business_request_reply(int $userId, int $reqId, string $reply): array
{
    business_ensure_schema();
    $reply = trim($reply);
    if ($reply === '') json(['error' => 'Please type your reply first.'], 422);
    $s = db()->prepare('SELECT message, request_type FROM business_requests WHERE id = ? AND business_user_id = ? LIMIT 1');
    $s->execute([$reqId, $userId]);
    $r = $s->fetch();
    if (!$r) json(['error' => 'Request not found.'], 404);
    $newMsg = trim((string) ($r['message'] ?? '')) . "\n\n[Business reply] " . mb_substr($reply, 0, 1500);
    db()->prepare("UPDATE business_requests SET message = ?, status = 'pending', reviewed_at = NULL WHERE id = ?")
        ->execute([mb_substr($newMsg, 0, 4000), $reqId]);
    business_offer_log($reqId, 'business_reply', 'business', '', $reply);
    if (function_exists('notify')) notify('Business replied to a request', 'A business answered your "needs more info" question — it is back in the review queue.');
    return business_requests_for_user($userId);
}

/* ==================== Job-offer consent chain (business → admin → student → parent) ==================== */

/** Business + student names for an offer, for notification text. */
function business_offer_meta(int $reqId): ?array
{
    $s = db()->prepare(
        "SELECT br.id, br.student_id, br.business_user_id, br.request_type, br.status, br.student_consent, br.parent_consent,
                br.message, ba.business_name, ba.category
         FROM business_requests br LEFT JOIN business_accounts ba ON ba.user_id = br.business_user_id
         WHERE br.id = ? LIMIT 1"
    );
    $s->execute([$reqId]);
    $r = $s->fetch();
    return $r ?: null;
}

/** Notify the student that an internship offer is waiting for their response. */
function business_offer_notify_student(int $reqId): void
{
    $r = business_offer_meta($reqId);
    if (!$r || empty($r['student_id'])) return;
    $sid = (int) $r['student_id'];
    $biz = (string) ($r['business_name'] ?? 'A local business');
    new_school_add_notification($sid, 'student', 'job_offer', 'New internship offer', "$biz would like to offer you an internship. Open your dashboard to accept or decline.", ['request_id' => $reqId]);
    try {
        $st = db()->prepare('SELECT s.email, u.email AS user_email, s.full_name FROM new_school_students s LEFT JOIN users u ON u.id = s.user_id WHERE s.id = ? LIMIT 1');
        $st->execute([$sid]);
        $row = $st->fetch();
        $email = (string) ($row['email'] ?: ($row['user_email'] ?? ''));
        if ($email !== '' && function_exists('mail_queue_enqueue')) {
            mail_queue_enqueue('notification', $email, 'You have an internship offer', "Hi " . (string) ($row['full_name'] ?? 'there') . ",\n\n$biz would like to offer you an internship through the Student Challenge. Sign in to your dashboard to accept or decline. If you accept, your parent/guardian will be asked to give consent.\n\n— FrantzCoutard.com");
        }
    } catch (Throwable $e) { if (app_debug()) error_log('offer notify student: ' . $e->getMessage()); }
}

/** Internship offers visible to a student (admin-approved), newest first. */
function business_offers_for_student(int $studentUserId): array
{
    business_ensure_schema();
    $st = new_school_fetch_student_by_user_id($studentUserId);
    if (!$st) return [];
    $s = db()->prepare(
        "SELECT br.*, UNIX_TIMESTAMP(br.created_at) AS created_ts,
                ba.business_name, ba.category, ba.contact_name
         FROM business_requests br LEFT JOIN business_accounts ba ON ba.user_id = br.business_user_id
         WHERE br.student_id = ? AND br.request_type = 'internship' AND br.status = 'approved'
         ORDER BY br.created_at DESC"
    );
    $s->execute([(int) $st['id']]);
    $age = (int) ($st['age'] ?? 0); // all offers belong to this one student
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'business_name' => (string) ($r['business_name'] ?? 'A local business'),
        'category' => (string) ($r['category'] ?? ''), 'contact_name' => (string) ($r['contact_name'] ?? ''),
        'message' => (string) ($r['message'] ?? ''),
        'job_title' => (string) ($r['job_title'] ?? 'Internship'), 'location' => (string) ($r['location'] ?? ''),
        'duration' => (string) ($r['duration'] ?? ''), 'stipend' => (string) ($r['stipend'] ?? ''),
        'working_hours' => (string) ($r['working_hours'] ?? ''), 'skills' => (string) ($r['skills'] ?? ''),
        'student_consent' => (string) $r['student_consent'], 'parent_consent' => (string) $r['parent_consent'],
        'decline_reason' => (string) ($r['decline_reason'] ?? ''), 'created_ts' => (int) $r['created_ts'],
        'resume_url' => (string) ($r['resume_url'] ?? ''),
        'unread' => business_offer_is_confirmed($r + ['age' => $age]) ? business_offer_unread_count((int) $r['id'], 'student') : 0,
        'stage' => business_offer_stage($r + ['age' => $age]), 'timeline' => business_offer_timeline((int) $r['id']),
    ], $s->fetchAll());
}

/** Internship offers the parent must consent to (child accepted), newest first. */
function business_offers_for_parent(int $parentUserId): array
{
    business_ensure_schema();
    $p = new_school_fetch_parent_by_user_id($parentUserId);
    if (!$p) return [];
    $s = db()->prepare(
        "SELECT br.*, UNIX_TIMESTAMP(br.created_at) AS created_ts,
                ba.business_name, ba.category, ba.contact_name, s.full_name AS student_name, s.age
         FROM business_requests br
         LEFT JOIN business_accounts ba ON ba.user_id = br.business_user_id
         LEFT JOIN new_school_students s ON s.id = br.student_id
         WHERE br.student_id = ? AND br.request_type = 'internship' AND br.status = 'approved' AND br.student_consent = 'accepted'
         ORDER BY br.created_at DESC"
    );
    $s->execute([(int) $p['student_id']]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'business_name' => (string) ($r['business_name'] ?? 'A local business'),
        'category' => (string) ($r['category'] ?? ''), 'contact_name' => (string) ($r['contact_name'] ?? ''),
        'student_name' => (string) ($r['student_name'] ?? 'your child'),
        'message' => (string) ($r['message'] ?? ''),
        'job_title' => (string) ($r['job_title'] ?? 'Internship'), 'location' => (string) ($r['location'] ?? ''),
        'duration' => (string) ($r['duration'] ?? ''), 'stipend' => (string) ($r['stipend'] ?? ''),
        'working_hours' => (string) ($r['working_hours'] ?? ''), 'skills' => (string) ($r['skills'] ?? ''),
        'student_consent' => (string) $r['student_consent'], 'parent_consent' => (string) $r['parent_consent'],
        'decline_reason' => (string) ($r['decline_reason'] ?? ''), 'created_ts' => (int) $r['created_ts'],
        'stage' => business_offer_stage($r), 'timeline' => business_offer_timeline((int) $r['id']),
    ], $s->fetchAll());
}

/** Student accepts/declines an internship offer. On accept → parent is asked to consent. */
function business_student_respond(int $studentUserId, int $reqId, string $decision, string $reason = '', string $resumeUrl = ''): array
{
    business_ensure_schema();
    $st = new_school_fetch_student_by_user_id($studentUserId);
    if (!$st) json(['error' => 'Student profile not found.'], 404);
    $chk = db()->prepare("SELECT id, business_user_id, student_consent FROM business_requests WHERE id = ? AND student_id = ? AND request_type = 'internship' AND status = 'approved' LIMIT 1");
    $chk->execute([$reqId, (int) $st['id']]);
    $r = $chk->fetch();
    if (!$r) json(['error' => 'Offer not found.'], 404);
    if ((string) $r['student_consent'] !== 'pending') json(['error' => 'You have already responded to this offer.'], 409);
    $dec = $decision === 'accept' ? 'accepted' : 'declined';
    // Only store a résumé on accept, and only if it is a valid uploaded/URL path.
    $resume = ($dec === 'accepted' && preg_match('#^(/api/uploads/|https?://)#', $resumeUrl)) ? mb_substr($resumeUrl, 0, 255) : null;
    db()->prepare('UPDATE business_requests SET student_consent = ?, resume_url = CASE WHEN ?="accepted" AND ? IS NOT NULL THEN ? ELSE resume_url END, declined_by = CASE WHEN ?="declined" THEN "student" ELSE declined_by END, decline_reason = CASE WHEN ?="declined" THEN ? ELSE decline_reason END WHERE id = ?')
        ->execute([$dec, $dec, $resume, $resume, $dec, $dec, mb_substr($reason, 0, 2000) ?: null, $reqId]);
    business_offer_log($reqId, $dec === 'accepted' ? 'student_accepted' : 'student_declined', 'student', (string) ($st['full_name'] ?? 'Student'), $reason);
    $meta = business_offer_meta($reqId);
    $biz = (string) ($meta['business_name'] ?? 'the business');
    $adult = (int) ($st['age'] ?? 0) >= 18; // 18+ interns confirm on their own; parent is informed, not gating
    if ($dec === 'accepted' && $adult) {
        // Adult student: acceptance confirms the internship outright — no parent gate.
        business_offer_log($reqId, 'confirmed', 'system', 'System', '');
        if ($meta) {
            $bizUid = (int) $meta['business_user_id'];
            try { new_school_add_notification(null, 'business', 'offer_confirmed', 'Internship confirmed 🎉', 'A student accepted your internship offer. Open your pipeline for their contact details.', ['request_id' => $reqId], $bizUid); } catch (Throwable $e) { /* non-fatal */ }
            if (function_exists('ecosystem_notify_user')) ecosystem_notify_user($bizUid, 'Internship offer: accepted 🎉', "🎉 Your internship offer has been accepted by the student. As the student is 18+, no parent/guardian consent is required. The program team will coordinate the next steps with you.");
        }
        // Keep the parent informed (informational only — not a consent request).
        new_school_add_notification((int) $st['id'], 'parent', 'job_offer_info', 'Internship confirmed', "Your child (18+) accepted an internship offer from $biz. As an adult student their acceptance is final — no consent is required from you. This message is for your information.", ['request_id' => $reqId]);
        try {
            $pp = db()->prepare('SELECT email, parent_full_name FROM new_school_parents WHERE student_id = ? LIMIT 1');
            $pp->execute([(int) $st['id']]);
            $prow = $pp->fetch();
            if ($prow && !empty($prow['email']) && function_exists('mail_queue_enqueue')) {
                mail_queue_enqueue('notification', (string) $prow['email'], 'Internship confirmed (for your information)', "Hi " . (string) ($prow['parent_full_name'] ?? 'there') . ",\n\nYour child (18 or older) has accepted an internship offer from $biz. As an adult student, their acceptance is final and no consent is required from you. This note is simply to keep you informed.\n\n— FrantzCoutard.com");
            }
        } catch (Throwable $e) { if (app_debug()) error_log('offer notify parent (adult info): ' . $e->getMessage()); }
    } elseif ($dec === 'accepted') {
        // Minor: ask the parent to consent.
        new_school_add_notification((int) $st['id'], 'parent', 'job_offer_consent', 'Consent needed: internship offer', "Your child accepted an internship offer from $biz. Please review and give consent in your dashboard.", ['request_id' => $reqId]);
        try {
            $pp = db()->prepare('SELECT email, parent_full_name FROM new_school_parents WHERE student_id = ? LIMIT 1');
            $pp->execute([(int) $st['id']]);
            $pr = $pp->fetch();
            if ($pr && !empty($pr['email']) && function_exists('mail_queue_enqueue')) {
                mail_queue_enqueue('notification', (string) $pr['email'], 'Consent needed: internship offer', "Hi " . (string) ($pr['parent_full_name'] ?? 'there') . ",\n\nYour child has accepted an internship offer from $biz. Please sign in to your parent dashboard to review and provide consent before anything proceeds.\n\n— FrantzCoutard.com");
            }
        } catch (Throwable $e) { if (app_debug()) error_log('offer notify parent: ' . $e->getMessage()); }
    } else {
        // Declined by student → tell the business (with reason).
        if ($meta && function_exists('ecosystem_notify_user')) ecosystem_notify_user((int) $meta['business_user_id'], 'Internship offer declined', "The student declined your internship offer." . ($reason !== '' ? "\n\nReason: " . $reason : ''));
    }
    return business_offers_for_student($studentUserId);
}

/** Parent gives/declines final consent for the internship offer. On consent → business notified. */
function business_parent_respond(int $parentUserId, int $reqId, string $decision, string $reason = ''): array
{
    business_ensure_schema();
    $p = new_school_fetch_parent_by_user_id($parentUserId);
    if (!$p) json(['error' => 'Parent profile not found.'], 404);
    $chk = db()->prepare("SELECT id, business_user_id, student_consent, parent_consent FROM business_requests WHERE id = ? AND student_id = ? AND request_type = 'internship' AND status = 'approved' LIMIT 1");
    $chk->execute([$reqId, (int) $p['student_id']]);
    $r = $chk->fetch();
    if (!$r) json(['error' => 'Offer not found.'], 404);
    if ((string) $r['student_consent'] !== 'accepted') json(['error' => 'This offer is not ready for parent consent yet.'], 409);
    if ((string) $r['parent_consent'] !== 'pending') json(['error' => 'You have already responded to this offer.'], 409);
    $dec = $decision === 'accept' ? 'accepted' : 'declined';
    db()->prepare('UPDATE business_requests SET parent_consent = ?, declined_by = CASE WHEN ?="declined" THEN "parent" ELSE declined_by END, decline_reason = CASE WHEN ?="declined" THEN ? ELSE decline_reason END WHERE id = ?')
        ->execute([$dec, $dec, $dec, mb_substr($reason, 0, 2000) ?: null, $reqId]);
    business_offer_log($reqId, $dec === 'accepted' ? 'parent_approved' : 'parent_declined', 'parent', (string) ($p['parent_full_name'] ?? 'Parent/Guardian'), $reason);
    if ($dec === 'accepted') business_offer_log($reqId, 'confirmed', 'system', 'System', '');
    $bizUid = (int) $r['business_user_id'];
    if ($dec === 'accepted') {
        try { new_school_add_notification(null, 'business', 'offer_confirmed', 'Internship confirmed 🎉', 'The student and parent/guardian have consented. Open your pipeline for their contact details.', ['request_id' => $reqId], $bizUid); } catch (Throwable $e) { /* non-fatal */ }
    }
    if (function_exists('ecosystem_notify_user')) {
        $msg = $dec === 'accepted'
            ? "🎉 Your internship offer has been accepted — the student and their parent/guardian have both consented. The program team will coordinate the next steps with you."
            : "The parent/guardian declined consent for your internship offer." . ($reason !== '' ? "\n\nReason: " . $reason : '');
        ecosystem_notify_user($bizUid, 'Internship offer: ' . ($dec === 'accepted' ? 'accepted 🎉' : 'declined'), $msg);
    }
    return business_offers_for_parent($parentUserId);
}

/**
 * True when an internship offer is fully confirmed: a minor needs parent consent,
 * an adult (18+) confirms on their own acceptance. Single source of truth for the
 * contact-release gate and the student ⇄ business chat gate.
 */
function business_offer_is_confirmed(array $r): bool
{
    $adult = (int) ($r['age'] ?? 0) >= 18;
    return (string) ($r['parent_consent'] ?? '') === 'accepted'
        || ($adult && (string) ($r['student_consent'] ?? '') === 'accepted');
}

/** All internship offers this business has made, with live stage + timeline (the Pipeline). */
function business_offers_pipeline(int $businessUserId): array
{
    business_ensure_schema();
    $s = db()->prepare(
        "SELECT br.*, UNIX_TIMESTAMP(br.created_at) AS created_ts,
                s.full_name AS student_name_live, s.email AS student_email, s.phone_number AS student_phone, s.age, s.user_id AS student_user_id,
                sch.school_name,
                p.parent_full_name, p.email AS parent_email, p.phone_number AS parent_phone
         FROM business_requests br
         LEFT JOIN new_school_students s ON s.id = br.student_id
         LEFT JOIN new_school_schools sch ON sch.id = s.school_id
         LEFT JOIN new_school_parents p ON p.student_id = br.student_id
         WHERE br.business_user_id = ? AND br.request_type = 'internship'
         ORDER BY br.created_at DESC"
    );
    $s->execute([$businessUserId]);
    return array_map(static function (array $r): array {
        // Contact + résumé are released to the business ONLY once the internship is confirmed.
        $confirmed = business_offer_is_confirmed($r);
        $contact = $confirmed ? [
            'student_email' => (string) ($r['student_email'] ?? ''),
            'student_phone' => (string) ($r['student_phone'] ?? ''),
            'parent_name' => (string) ($r['parent_full_name'] ?? ''),
            'parent_email' => (string) ($r['parent_email'] ?? ''),
            'parent_phone' => (string) ($r['parent_phone'] ?? ''),
        ] : null;
        return [
            'id' => (int) $r['id'],
            'job_title' => (string) ($r['job_title'] ?? 'Internship'),
            'student_name' => (string) ($r['student_name_live'] ?? $r['student_name'] ?? 'Student'),
            'school_name' => (string) ($r['school_name'] ?? $r['school_name'] ?? ''),
            'location' => (string) ($r['location'] ?? ''), 'duration' => (string) ($r['duration'] ?? ''),
            'stipend' => (string) ($r['stipend'] ?? ''), 'working_hours' => (string) ($r['working_hours'] ?? ''),
            'skills' => (string) ($r['skills'] ?? ''), 'message' => (string) ($r['message'] ?? ''),
            'status' => (string) $r['status'], 'student_consent' => (string) ($r['student_consent'] ?? 'pending'),
            'parent_consent' => (string) ($r['parent_consent'] ?? 'pending'), 'admin_note' => (string) ($r['admin_note'] ?? ''),
            'decline_reason' => (string) ($r['decline_reason'] ?? ''), 'created_ts' => (int) $r['created_ts'],
            'resume_url' => $confirmed ? (string) ($r['resume_url'] ?? '') : '',
            'student_user_id' => (int) ($r['student_user_id'] ?? 0),
            'unread' => $confirmed ? business_offer_unread_count((int) $r['id'], 'business') : 0,
            'stage' => business_offer_stage($r),
            'contact' => $contact,
            'timeline' => business_offer_timeline((int) $r['id']),
        ];
    }, $s->fetchAll());
}

/* ==================== Internship offer chat (student ⇄ business, admin oversight) ==================== */

/** Fetch a raw internship offer row by id (or null). Includes the student's age + user id. */
function business_offer_row(int $reqId): ?array
{
    business_ensure_schema();
    $s = db()->prepare(
        "SELECT br.*, s.user_id AS student_user_id, s.age, s.id AS ns_student_id
         FROM business_requests br
         LEFT JOIN new_school_students s ON s.id = br.student_id
         WHERE br.id = ? AND br.request_type = 'internship' LIMIT 1"
    );
    $s->execute([$reqId]);
    $r = $s->fetch();
    return $r ?: null;
}

/** Messages on an internship offer thread, oldest first. */
function business_offer_messages_list(int $reqId): array
{
    business_ensure_schema();
    $s = db()->prepare(
        "SELECT m.id, m.sender_role, m.body, m.attachment_url, UNIX_TIMESTAMP(m.created_at) AS ts, u.full_name AS sender_name
         FROM business_offer_messages m
         LEFT JOIN users u ON u.id = m.sender_user_id
         WHERE m.request_id = ? ORDER BY m.created_at ASC, m.id ASC"
    );
    $s->execute([$reqId]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'sender_role' => (string) $r['sender_role'],
        'attachment_url' => (string) ($r['attachment_url'] ?? ''),
        'sender_name' => (string) ($r['sender_name'] ?? ucfirst((string) $r['sender_role'])),
        'body' => (string) $r['body'],
        'ts' => (int) $r['ts'],
    ], $s->fetchAll());
}

/** Mark all messages the given side did NOT send as read. */
function business_offer_messages_mark_read(int $reqId, string $side): void
{
    if (!in_array($side, ['student', 'business'], true)) return;
    $col = $side === 'student' ? 'read_by_student' : 'read_by_business';
    db()->prepare("UPDATE business_offer_messages SET $col = 1 WHERE request_id = ? AND sender_role <> ?")->execute([$reqId, $side]);
}

/** Count messages the given side has not read yet (sent by someone else). */
function business_offer_unread_count(int $reqId, string $side): int
{
    if (!in_array($side, ['student', 'business'], true)) return 0;
    $col = $side === 'student' ? 'read_by_student' : 'read_by_business';
    $s = db()->prepare("SELECT COUNT(*) FROM business_offer_messages WHERE request_id = ? AND sender_role <> ? AND $col = 0");
    $s->execute([$reqId, $side]);
    return (int) $s->fetchColumn();
}

/** Append a message to an offer thread and notify the other parties. */
function business_offer_message_add(int $reqId, string $senderRole, ?int $senderUserId, string $body, string $attachmentUrl = ''): void
{
    business_ensure_schema();
    $body = trim($body);
    $attach = preg_match('#^(/api/uploads/|https?://)#', $attachmentUrl) ? mb_substr($attachmentUrl, 0, 255) : '';
    if ($body === '' && $attach === '') json(['error' => 'Message cannot be empty.'], 422);
    db()->prepare(
        'INSERT INTO business_offer_messages (request_id, sender_role, sender_user_id, body, attachment_url, read_by_student, read_by_business)
         VALUES (?,?,?,?,?,?,?)'
    )->execute([
        $reqId, $senderRole, $senderUserId, mb_substr($body, 0, 4000), $attach ?: null,
        $senderRole === 'student' ? 1 : 0,
        $senderRole === 'business' ? 1 : 0,
    ]);
    $r = business_offer_row($reqId);
    if (!$r) return;
    $biz = (int) ($r['business_user_id'] ?? 0);
    $nsStudentId = (int) ($r['ns_student_id'] ?? $r['student_id'] ?? 0);
    // Notify the student (unless they sent it).
    if ($senderRole !== 'student' && $nsStudentId > 0) {
        new_school_add_notification($nsStudentId, 'student', 'chat', 'New message on your internship', 'You have a new message about your internship offer. Open it to reply.', ['request_id' => $reqId]);
    }
    // Notify the business (unless they sent it) — bell (per-user) + email.
    if ($senderRole !== 'business' && $biz > 0) {
        try { new_school_add_notification(null, 'business', 'chat', 'New message on an internship', 'You have a new message about a confirmed internship. Open your pipeline to reply.', ['request_id' => $reqId], $biz); } catch (Throwable $e) { /* non-fatal */ }
        if (function_exists('ecosystem_notify_user')) ecosystem_notify_user($biz, 'New message on an internship', 'You have a new message about a confirmed internship. Open your pipeline to reply.');
    }
}

/* ==================== Sponsor job posts (global, age-filtered) + applications + chat ==================== */

// A sponsor may attach up to this many custom questions to a job; each answer is
// capped at this many words. Mirrors the scholarship-answer validation model.
const NS_JOB_MAX_QUESTIONS = 12;
const NS_JOB_ANSWER_WORD_LIMIT = 200;

/** Self-healing schema for sponsor jobs, applications and their 1:1 chat threads. */
function sponsor_jobs_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    // A job a sponsor posts. Goes to admin as 'pending'; once 'approved' it is
    // visible to every New School student whose age >= min_age. 'closed' hides it.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS sponsor_jobs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sponsor_user_id INT NOT NULL,
            title VARCHAR(160) NOT NULL,
            description TEXT DEFAULT NULL,
            location VARCHAR(160) DEFAULT NULL,
            stipend VARCHAR(120) DEFAULT NULL,
            skills VARCHAR(255) DEFAULT NULL,
            min_age TINYINT UNSIGNED NOT NULL DEFAULT 12,
            questions LONGTEXT DEFAULT NULL,
            attachment_url VARCHAR(255) DEFAULT NULL,
            status ENUM('pending','approved','declined','closed') NOT NULL DEFAULT 'pending',
            admin_note TEXT DEFAULT NULL,
            reviewed_by_user_id INT DEFAULT NULL,
            reviewed_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_sjob_sponsor (sponsor_user_id),
            INDEX idx_sjob_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    // One application per student per job (UNIQUE); answers stored as a JSON array
    // of {key,question,answer}. Résumé released to the sponsor only once accepted.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS sponsor_job_applications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            job_id INT NOT NULL,
            student_id INT NOT NULL,
            student_user_id INT DEFAULT NULL,
            answers LONGTEXT DEFAULT NULL,
            resume_url VARCHAR(255) DEFAULT NULL,
            status ENUM('submitted','accepted','declined') NOT NULL DEFAULT 'submitted',
            decline_reason TEXT DEFAULT NULL,
            parent_consent VARCHAR(12) NOT NULL DEFAULT 'not_required',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_job_student (job_id, student_id),
            INDEX idx_sja_job (job_id),
            INDEX idx_sja_student (student_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    // Child-safety: a minor applicant's chat + résumé stay closed until a parent
    // consents. Self-heal the column on already-created tables.
    try {
        $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sponsor_job_applications' AND COLUMN_NAME = 'parent_consent'")->fetchColumn();
        if ((int) $has === 0) $pdo->exec("ALTER TABLE sponsor_job_applications ADD COLUMN parent_consent VARCHAR(12) NOT NULL DEFAULT 'not_required'");
    } catch (Throwable $e) { if (app_debug()) error_log('sponsor_job_applications parent_consent: ' . $e->getMessage()); }
    // Direct sponsor ⇄ student chat (admin oversight) once an application is accepted.
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS sponsor_application_messages (
            id INT AUTO_INCREMENT PRIMARY KEY,
            application_id INT NOT NULL,
            sender_role ENUM('student','sponsor','admin') NOT NULL,
            sender_user_id INT DEFAULT NULL,
            body TEXT NOT NULL,
            attachment_url VARCHAR(255) DEFAULT NULL,
            read_by_student TINYINT(1) NOT NULL DEFAULT 0,
            read_by_sponsor TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sam_app (application_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $ready = true;
}

/** Decode a job's questions JSON into a clean list of {key,question}. */
function sponsor_job_questions_decode(?string $json): array
{
    if (!$json) return [];
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) return [];
    $out = [];
    foreach ($decoded as $q) {
        if (!is_array($q)) continue;
        $key = trim((string) ($q['key'] ?? ''));
        $question = trim((string) ($q['question'] ?? ''));
        if ($question === '') continue;
        if ($key === '') $key = 'q' . (count($out) + 1);
        $out[] = ['key' => $key, 'question' => $question];
    }
    return $out;
}

/** Sponsor posts a new job (goes to admin as pending). Notifies admins. */
function sponsor_job_create(int $sponsorUserId, array $body): array
{
    sponsor_jobs_ensure_schema();
    $s = static fn(string $k, int $max): string => mb_substr(trim((string) field($body, $k)), 0, $max);
    $title = $s('title', 160);
    $description = mb_substr(trim((string) field($body, 'description')), 0, 4000);
    if ($title === '') json(['error' => 'A job title is required.'], 422);
    if ($description === '') json(['error' => 'Please describe the job.'], 422);
    // min_age / questions are non-string fields — read them straight off $body
    // (field() would cast them to a string).
    $minAge = (int) ($body['min_age'] ?? 12);
    if ($minAge < 12) $minAge = 12;
    if ($minAge > 99) $minAge = 99;
    // Questions: up to NS_JOB_MAX_QUESTIONS non-empty entries.
    $rawQ = $body['questions'] ?? null;
    $questions = [];
    if (is_array($rawQ)) {
        foreach ($rawQ as $q) {
            $question = is_array($q) ? trim((string) ($q['question'] ?? '')) : trim((string) $q);
            if ($question === '') continue;
            $questions[] = ['key' => 'q' . (count($questions) + 1), 'question' => mb_substr($question, 0, 500)];
            if (count($questions) >= NS_JOB_MAX_QUESTIONS) break;
        }
    }
    $attach = (string) field($body, 'attachment_url');
    $attach = preg_match('#^(/api/uploads/|https?://)#', $attach) ? mb_substr($attach, 0, 255) : null;
    db()->prepare(
        'INSERT INTO sponsor_jobs (sponsor_user_id, title, description, location, stipend, skills, min_age, questions, attachment_url, status)
         VALUES (?,?,?,?,?,?,?,?,?,\'pending\')'
    )->execute([
        $sponsorUserId, $title, $description, $s('location', 160) ?: null, $s('stipend', 120) ?: null,
        $s('skills', 255) ?: null, $minAge,
        $questions !== [] ? json_encode($questions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        $attach,
    ]);
    // Best-effort admin alert — must never fail the job creation itself.
    try { if (function_exists('notify')) notify('New sponsor job awaiting approval', "A sponsor posted a job \"$title\" (min age $minAge). Review it in the admin Job Approvals tab."); }
    catch (Throwable $e) { if (app_debug()) error_log('sponsor_job_create notify: ' . $e->getMessage()); }
    return sponsor_jobs_for_sponsor($sponsorUserId);
}

/** Shape one job row for output, optionally with its questions + application count. */
function sponsor_job_public_shape(array $r, bool $withQuestions = true): array
{
    return [
        'id' => (int) $r['id'],
        'title' => (string) $r['title'],
        'description' => (string) ($r['description'] ?? ''),
        'location' => (string) ($r['location'] ?? ''),
        'stipend' => (string) ($r['stipend'] ?? ''),
        'skills' => (string) ($r['skills'] ?? ''),
        'min_age' => (int) ($r['min_age'] ?? 12),
        'attachment_url' => (string) ($r['attachment_url'] ?? ''),
        'status' => (string) $r['status'],
        'admin_note' => (string) ($r['admin_note'] ?? ''),
        'questions' => $withQuestions ? sponsor_job_questions_decode($r['questions'] ?? null) : [],
        'created_ts' => (int) ($r['created_ts'] ?? 0),
    ];
}

/** A sponsor's own jobs (newest first) with live application counts. */
function sponsor_jobs_for_sponsor(int $sponsorUserId): array
{
    sponsor_jobs_ensure_schema();
    $s = db()->prepare(
        "SELECT j.*, UNIX_TIMESTAMP(j.created_at) AS created_ts,
                (SELECT COUNT(*) FROM sponsor_job_applications a WHERE a.job_id = j.id) AS app_count,
                (SELECT COUNT(*) FROM sponsor_job_applications a WHERE a.job_id = j.id AND a.status = 'submitted') AS app_new
         FROM sponsor_jobs j WHERE j.sponsor_user_id = ? ORDER BY j.created_at DESC"
    );
    $s->execute([$sponsorUserId]);
    return array_map(static function (array $r): array {
        $job = sponsor_job_public_shape($r);
        $job['app_count'] = (int) ($r['app_count'] ?? 0);
        $job['app_new'] = (int) ($r['app_new'] ?? 0);
        return $job;
    }, $s->fetchAll());
}

/** Shape one application row for the sponsor/admin manage view. Résumé + chat
 *  open only once the application is fully confirmed (accepted + any required
 *  parent consent) — never for a minor still awaiting a parent's yes. */
function sponsor_application_shape(array $r): array
{
    $confirmed = sponsor_application_is_accepted($r); // accepted + consent-safe
    $pc = (string) ($r['parent_consent'] ?? 'not_required');
    $answers = json_decode((string) ($r['answers'] ?? ''), true);
    return [
        'id' => (int) $r['id'],
        'job_id' => (int) $r['job_id'],
        'job_title' => (string) ($r['job_title'] ?? ''),
        'student_name' => (string) ($r['student_name'] ?? 'Student'),
        'school_name' => (string) ($r['school_name'] ?? ''),
        'answers' => is_array($answers) ? $answers : [],
        'resume_url' => $confirmed ? (string) ($r['resume_url'] ?? '') : '',
        'status' => (string) $r['status'],
        'parent_consent' => $pc,
        'awaiting_parent' => (string) ($r['status'] ?? '') === 'accepted' && $pc === 'pending',
        'decline_reason' => (string) ($r['decline_reason'] ?? ''),
        'student_user_id' => (int) ($r['student_user_id'] ?? 0),
        'unread' => $confirmed ? sponsor_application_unread_count((int) $r['id'], 'sponsor') : 0,
        'created_ts' => (int) ($r['created_ts'] ?? 0),
    ];
}

/** All applications for one job (sponsor manage view). Caller must verify job ownership. */
function sponsor_job_applications_for_job(int $jobId): array
{
    sponsor_jobs_ensure_schema();
    $s = db()->prepare(
        "SELECT a.*, UNIX_TIMESTAMP(a.created_at) AS created_ts, j.title AS job_title,
                st.full_name AS student_name, sch.school_name
         FROM sponsor_job_applications a
         JOIN sponsor_jobs j ON j.id = a.job_id
         LEFT JOIN new_school_students st ON st.id = a.student_id
         LEFT JOIN new_school_schools sch ON sch.id = st.school_id
         WHERE a.job_id = ? ORDER BY (a.status = 'submitted') DESC, a.created_at DESC"
    );
    $s->execute([$jobId]);
    return array_map('sponsor_application_shape', $s->fetchAll());
}

/** Fetch a job row (or null). */
function sponsor_job_row(int $jobId): ?array
{
    sponsor_jobs_ensure_schema();
    $s = db()->prepare('SELECT * FROM sponsor_jobs WHERE id = ? LIMIT 1');
    $s->execute([$jobId]);
    return $s->fetch() ?: null;
}

/** Global, age-filtered board for a student. Each job carries the student's own application (if any). */
function sponsor_jobs_for_student(array $student): array
{
    sponsor_jobs_ensure_schema();
    $studentId = (int) ($student['id'] ?? 0);
    $age = (int) ($student['age'] ?? 0);
    if ($studentId <= 0) return [];
    // A student below a job's min_age (or with no age set → age 0) never sees an
    // open job. But a job the student has ALREADY applied to stays visible even if
    // the sponsor later closes it, so an accepted student's chat + status persist.
    $s = db()->prepare(
        "SELECT j.*, UNIX_TIMESTAMP(j.created_at) AS created_ts,
                a.id AS app_id, a.status AS app_status, a.answers AS app_answers, a.decline_reason AS app_decline, a.parent_consent AS app_consent
         FROM sponsor_jobs j
         LEFT JOIN sponsor_job_applications a ON a.job_id = j.id AND a.student_id = ?
         WHERE (j.status = 'approved' AND j.min_age <= ?) OR a.id IS NOT NULL
         ORDER BY j.created_at DESC"
    );
    $s->execute([$studentId, $age]);
    return array_map(static function (array $r): array {
        $job = sponsor_job_public_shape($r);
        $sp = db()->prepare('SELECT org_name FROM ecosystem_accounts WHERE user_id = ? LIMIT 1');
        $sp->execute([(int) $r['sponsor_user_id']]);
        $job['sponsor_name'] = (string) ($sp->fetchColumn() ?: 'A sponsor');
        if (!empty($r['app_id'])) {
            $ans = json_decode((string) ($r['app_answers'] ?? ''), true);
            $pc = (string) ($r['app_consent'] ?? 'not_required');
            // Chat opens for the student only once fully confirmed (accepted +
            // any required parent consent).
            $confirmed = (string) ($r['app_status'] ?? '') === 'accepted' && in_array($pc, ['not_required', 'accepted'], true);
            $job['application'] = [
                'id' => (int) $r['app_id'],
                'status' => (string) ($r['app_status'] ?? ''),
                'answers' => is_array($ans) ? $ans : [],
                'decline_reason' => (string) ($r['app_decline'] ?? ''),
                'parent_consent' => $pc,
                'awaiting_parent' => (string) ($r['app_status'] ?? '') === 'accepted' && $pc === 'pending',
                'chat_open' => $confirmed,
                'unread' => $confirmed ? sponsor_application_unread_count((int) $r['app_id'], 'student') : 0,
            ];
        } else {
            $job['application'] = null;
        }
        return $job;
    }, $s->fetchAll());
}

/** Student applies (or edits a still-submitted application) with per-question answers. */
function sponsor_job_apply(array $student, int $jobId, array $answers, string $resumeUrl): array
{
    sponsor_jobs_ensure_schema();
    $studentId = (int) ($student['id'] ?? 0);
    $age = (int) ($student['age'] ?? 0);
    $job = sponsor_job_row($jobId);
    if (!$job || (string) $job['status'] !== 'approved') json(['error' => 'This job is no longer open.'], 404);
    if ($age < (int) $job['min_age']) json(['error' => 'You are not eligible for this job.'], 403);
    // Block editing once the sponsor has acted on it.
    $existing = db()->prepare('SELECT id, status FROM sponsor_job_applications WHERE job_id = ? AND student_id = ? LIMIT 1');
    $existing->execute([$jobId, $studentId]);
    $ex = $existing->fetch();
    if ($ex && (string) $ex['status'] !== 'submitted') json(['error' => 'Your application has already been reviewed and cannot be changed.'], 409);
    // Validate answers against the job's questions.
    $questions = sponsor_job_questions_decode($job['questions'] ?? null);
    $byKey = [];
    foreach ($answers as $item) {
        if (!is_array($item)) continue;
        $byKey[trim((string) ($item['key'] ?? ''))] = trim((string) ($item['answer'] ?? ''));
    }
    $clean = [];
    foreach ($questions as $q) {
        $answer = (string) ($byKey[$q['key']] ?? '');
        if ($answer === '') throw new RuntimeException('Please answer every question before you apply.');
        if (new_school_word_count($answer) > NS_JOB_ANSWER_WORD_LIMIT) {
            throw new RuntimeException('Each answer must be ' . NS_JOB_ANSWER_WORD_LIMIT . ' words or fewer.');
        }
        $clean[] = ['key' => $q['key'], 'question' => $q['question'], 'answer' => $answer];
    }
    $resume = preg_match('#^(/api/uploads/|https?://)#', $resumeUrl) ? mb_substr($resumeUrl, 0, 255) : null;
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // Conditional upsert: only overwrite a row that is still 'submitted'. If a
    // sponsor accepted/declined in the tiny window since the check above, the
    // concurrent re-submit becomes a no-op instead of reverting their decision.
    db()->prepare(
        'INSERT INTO sponsor_job_applications (job_id, student_id, student_user_id, answers, resume_url, status)
         VALUES (?,?,?,?,?,\'submitted\')
         ON DUPLICATE KEY UPDATE
            answers = IF(status = \'submitted\', VALUES(answers), answers),
            resume_url = IF(status = \'submitted\', VALUES(resume_url), resume_url),
            updated_at = IF(status = \'submitted\', NOW(), updated_at)'
    )->execute([$jobId, $studentId, (int) ($student['user_id'] ?? 0), $json, $resume]);
    // Notify the sponsor (email) that a new application arrived.
    if (function_exists('ecosystem_notify_user')) {
        ecosystem_notify_user((int) $job['sponsor_user_id'], 'New job application', 'A student applied to your job "' . (string) $job['title'] . '". Open the Applications tab in your sponsor dashboard to review it.');
    }
    return sponsor_jobs_for_student($student);
}

/** Sponsor closes / reopens one of their own jobs. */
function sponsor_job_set_status(int $jobId, string $status, int $sponsorUserId): array
{
    sponsor_jobs_ensure_schema();
    if (!in_array($status, ['approved', 'closed'], true)) json(['error' => 'Invalid action.'], 422);
    $job = sponsor_job_row($jobId);
    if (!$job || (int) $job['sponsor_user_id'] !== $sponsorUserId) json(['error' => 'Job not found.'], 404);
    // Only an approved job may be closed, and only a closed job reopened.
    $cur = (string) $job['status'];
    if ($status === 'closed' && $cur !== 'approved') json(['error' => 'Only a live job can be closed.'], 409);
    if ($status === 'approved' && $cur !== 'closed') json(['error' => 'Only a closed job can be reopened.'], 409);
    db()->prepare('UPDATE sponsor_jobs SET status = ? WHERE id = ?')->execute([$status, $jobId]);
    return sponsor_jobs_for_sponsor($sponsorUserId);
}

/** Sponsor accepts/declines an application on their own job. On accept → chat + résumé open. */
function sponsor_application_respond(int $appId, string $decision, string $reason, int $sponsorUserId): array
{
    sponsor_jobs_ensure_schema();
    $row = sponsor_application_row($appId);
    if (!$row || (int) $row['sponsor_user_id'] !== $sponsorUserId) json(['error' => 'Application not found.'], 404);
    if ((string) $row['status'] !== 'submitted') json(['error' => 'You have already responded to this application.'], 409);
    $dec = $decision === 'accept' ? 'accepted' : 'declined';
    if ($dec === 'declined' && trim($reason) === '') json(['error' => 'Please give a short reason when declining.'], 422);
    $nsStudentId = (int) ($row['ns_student_id'] ?? $row['student_id'] ?? 0);
    $isMinor = (int) ($row['student_age'] ?? 0) < 18 && (int) ($row['student_age'] ?? 0) > 0;
    // On accept: a minor needs a parent's yes before chat/résumé open; an adult
    // (18+) confirms on their own, so no parent gate.
    $consent = $dec === 'accepted' ? ($isMinor ? 'pending' : 'not_required') : 'not_required';
    db()->prepare('UPDATE sponsor_job_applications SET status = ?, parent_consent = ?, decline_reason = CASE WHEN ?="declined" THEN ? ELSE decline_reason END WHERE id = ?')
        ->execute([$dec, $consent, $dec, mb_substr($reason, 0, 2000) ?: null, $appId]);
    $jobTitle = (string) ($row['job_title'] ?? 'a job');
    if ($nsStudentId > 0) {
        if ($dec === 'accepted' && $isMinor) {
            $title = 'Your application was accepted — parent consent needed';
            $msg = "A sponsor accepted your application for \"$jobTitle\". Your parent/guardian must approve before you can chat with them.";
        } else {
            $title = $dec === 'accepted' ? 'Your job application was accepted 🎉' : 'Update on your job application';
            $msg = $dec === 'accepted'
                ? "The sponsor accepted your application for \"$jobTitle\". Open the Sponsor Jobs tab to chat with them."
                : "The sponsor could not move forward with your application for \"$jobTitle\"." . ($reason !== '' ? " Reason: $reason" : '');
        }
        // Best-effort: a notification hiccup must never fail the accept/decline itself.
        try { new_school_add_notification($nsStudentId, 'student', 'job_offer', $title, $msg, ['application_id' => $appId]); }
        catch (Throwable $e) { if (app_debug()) error_log('sponsor_application_respond notify: ' . $e->getMessage()); }
        // Ask the parent to consent (minor + accepted only).
        if ($dec === 'accepted' && $isMinor) {
            try { new_school_add_notification($nsStudentId, 'parent', 'job_offer_consent', 'Consent needed: sponsor opportunity', "A sponsor accepted your child's application for \"$jobTitle\". Please review and give consent in your dashboard before they connect.", ['application_id' => $appId]); }
            catch (Throwable $e) { if (app_debug()) error_log('sponsor_application_respond parent notify: ' . $e->getMessage()); }
        }
    }
    return sponsor_job_applications_for_job((int) $row['job_id']);
}

/** Sponsor-opportunity consents for a parent's child (pending first). Powers the
 *  parent dashboard's consent card for accepted-but-minor applications. */
function sponsor_consents_for_parent(int $parentUserId): array
{
    sponsor_jobs_ensure_schema();
    $p = new_school_fetch_parent_by_user_id($parentUserId);
    if (!$p) return [];
    $s = db()->prepare(
        "SELECT a.id, a.parent_consent, a.status, j.title AS job_title, ea.org_name AS sponsor_name,
                UNIX_TIMESTAMP(a.updated_at) AS ts
         FROM sponsor_job_applications a
         JOIN sponsor_jobs j ON j.id = a.job_id
         LEFT JOIN ecosystem_accounts ea ON ea.user_id = j.sponsor_user_id
         WHERE a.student_id = ? AND a.status = 'accepted' AND a.parent_consent IN ('pending','accepted','declined')
         ORDER BY (a.parent_consent = 'pending') DESC, a.updated_at DESC"
    );
    $s->execute([(int) $p['student_id']]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'job_title' => (string) ($r['job_title'] ?? ''),
        'sponsor_name' => (string) ($r['sponsor_name'] ?? 'A sponsor'),
        'parent_consent' => (string) $r['parent_consent'],
        'ts' => (int) ($r['ts'] ?? 0),
    ], $s->fetchAll());
}

/** Parent gives/declines consent for a minor's accepted sponsor application.
 *  On consent the sponsor↔student chat + résumé become available. */
function sponsor_application_parent_consent(int $parentUserId, int $appId, string $decision): array
{
    sponsor_jobs_ensure_schema();
    $p = new_school_fetch_parent_by_user_id($parentUserId);
    if (!$p) json(['error' => 'Parent profile not found.'], 404);
    $row = sponsor_application_row($appId);
    if (!$row || (int) ($row['student_id'] ?? 0) !== (int) $p['student_id']) json(['error' => 'Application not found.'], 404);
    if ((string) $row['status'] !== 'accepted') json(['error' => 'This application is not ready for consent yet.'], 409);
    if ((string) ($row['parent_consent'] ?? '') !== 'pending') json(['error' => 'You have already responded to this.'], 409);
    $dec = $decision === 'accept' ? 'accepted' : 'declined';
    db()->prepare('UPDATE sponsor_job_applications SET parent_consent = ? WHERE id = ?')->execute([$dec, $appId]);
    $sponsorUid = (int) ($row['sponsor_user_id'] ?? 0);
    $nsStudentId = (int) ($row['ns_student_id'] ?? 0);
    $jobTitle = (string) ($row['job_title'] ?? 'a job');
    if ($dec === 'accepted') {
        if (function_exists('ecosystem_notify_user')) ecosystem_notify_user($sponsorUid, 'Parent consent received', "A parent/guardian approved the connection for \"$jobTitle\". You can now chat with the student.");
        if ($nsStudentId > 0) { try { new_school_add_notification($nsStudentId, 'student', 'job_offer', 'Parent consent received 🎉', "Your parent/guardian approved — you can now chat with the sponsor about \"$jobTitle\".", ['application_id' => $appId]); } catch (Throwable $e) { /* non-fatal */ } }
    } else {
        if (function_exists('ecosystem_notify_user')) ecosystem_notify_user($sponsorUid, 'Parent declined the connection', "A parent/guardian declined consent for \"$jobTitle\".");
    }
    return sponsor_consents_for_parent($parentUserId);
}

/* ---- Sponsor application chat (student ⇄ sponsor, admin oversight) ---- */

/** Fetch an application joined to its job + student (for gating). */
function sponsor_application_row(int $appId): ?array
{
    sponsor_jobs_ensure_schema();
    $s = db()->prepare(
        "SELECT a.*, j.sponsor_user_id, j.title AS job_title,
                st.user_id AS ns_user_id, st.id AS ns_student_id, st.age AS student_age
         FROM sponsor_job_applications a
         JOIN sponsor_jobs j ON j.id = a.job_id
         LEFT JOIN new_school_students st ON st.id = a.student_id
         WHERE a.id = ? LIMIT 1"
    );
    $s->execute([$appId]);
    return $s->fetch() ?: null;
}

/**
 * The gate that opens the sponsor⇄student chat and releases the résumé. Accepted
 * is necessary but NOT sufficient for a minor: an under-18 applicant also needs a
 * recorded parent consent. Fails CLOSED — an unknown/pending consent keeps the
 * channel shut, so a self-registered adult sponsor can never reach a child
 * without a parent's yes.
 */
function sponsor_application_is_accepted(array $app): bool
{
    if ((string) ($app['status'] ?? '') !== 'accepted') return false;
    $pc = (string) ($app['parent_consent'] ?? 'not_required');
    return in_array($pc, ['not_required', 'accepted'], true);
}

function sponsor_application_messages_list(int $appId): array
{
    sponsor_jobs_ensure_schema();
    $s = db()->prepare(
        "SELECT m.id, m.sender_role, m.body, m.attachment_url, UNIX_TIMESTAMP(m.created_at) AS ts, u.full_name AS sender_name
         FROM sponsor_application_messages m LEFT JOIN users u ON u.id = m.sender_user_id
         WHERE m.application_id = ? ORDER BY m.created_at ASC, m.id ASC"
    );
    $s->execute([$appId]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'],
        'sender_role' => (string) $r['sender_role'],
        'attachment_url' => (string) ($r['attachment_url'] ?? ''),
        'sender_name' => (string) ($r['sender_name'] ?? ucfirst((string) $r['sender_role'])),
        'body' => (string) $r['body'],
        'ts' => (int) $r['ts'],
    ], $s->fetchAll());
}

function sponsor_application_messages_mark_read(int $appId, string $side): void
{
    if (!in_array($side, ['student', 'sponsor'], true)) return;
    $col = $side === 'student' ? 'read_by_student' : 'read_by_sponsor';
    db()->prepare("UPDATE sponsor_application_messages SET $col = 1 WHERE application_id = ? AND sender_role <> ?")->execute([$appId, $side]);
}

function sponsor_application_unread_count(int $appId, string $side): int
{
    if (!in_array($side, ['student', 'sponsor'], true)) return 0;
    $col = $side === 'student' ? 'read_by_student' : 'read_by_sponsor';
    $s = db()->prepare("SELECT COUNT(*) FROM sponsor_application_messages WHERE application_id = ? AND sender_role <> ? AND $col = 0");
    $s->execute([$appId, $side]);
    return (int) $s->fetchColumn();
}

/** Append a chat message on an accepted application and notify the other party. */
function sponsor_application_message_add(int $appId, string $senderRole, ?int $senderUserId, string $body, string $attachmentUrl = ''): void
{
    sponsor_jobs_ensure_schema();
    $body = trim($body);
    $attach = preg_match('#^(/api/uploads/|https?://)#', $attachmentUrl) ? mb_substr($attachmentUrl, 0, 255) : '';
    if ($body === '' && $attach === '') json(['error' => 'Message cannot be empty.'], 422);
    db()->prepare(
        'INSERT INTO sponsor_application_messages (application_id, sender_role, sender_user_id, body, attachment_url, read_by_student, read_by_sponsor)
         VALUES (?,?,?,?,?,?,?)'
    )->execute([
        $appId, $senderRole, $senderUserId, mb_substr($body, 0, 4000), $attach ?: null,
        $senderRole === 'student' ? 1 : 0,
        $senderRole === 'sponsor' ? 1 : 0,
    ]);
    $r = sponsor_application_row($appId);
    if (!$r) return;
    $sponsorUid = (int) ($r['sponsor_user_id'] ?? 0);
    $nsStudentId = (int) ($r['ns_student_id'] ?? $r['student_id'] ?? 0);
    if ($senderRole !== 'student' && $nsStudentId > 0) {
        try { new_school_add_notification($nsStudentId, 'student', 'chat', 'New message about a job', 'You have a new message about your job application. Open it to reply.', ['application_id' => $appId]); }
        catch (Throwable $e) { if (app_debug()) error_log('sponsor chat notify student: ' . $e->getMessage()); }
    }
    if ($senderRole !== 'sponsor' && $sponsorUid > 0 && function_exists('ecosystem_notify_user')) {
        try { ecosystem_notify_user($sponsorUid, 'New message on a job application', 'You have a new message about a job application. Open the Applications tab to reply.'); }
        catch (Throwable $e) { if (app_debug()) error_log('sponsor chat notify sponsor: ' . $e->getMessage()); }
    }
}

/* ---- Admin: sponsor job approvals ---- */

/** All sponsor jobs (pending first) for the admin approvals queue. */
function sponsor_jobs_all(): array
{
    sponsor_jobs_ensure_schema();
    $rows = db()->query(
        "SELECT j.*, UNIX_TIMESTAMP(j.created_at) AS created_ts, ea.org_name AS sponsor_name,
                (SELECT COUNT(*) FROM sponsor_job_applications a WHERE a.job_id = j.id) AS app_count
         FROM sponsor_jobs j LEFT JOIN ecosystem_accounts ea ON ea.user_id = j.sponsor_user_id
         ORDER BY (j.status = 'pending') DESC, j.created_at DESC"
    )->fetchAll();
    return array_map(static function (array $r): array {
        $job = sponsor_job_public_shape($r);
        $job['sponsor_name'] = (string) ($r['sponsor_name'] ?? ('Sponsor #' . $r['sponsor_user_id']));
        $job['app_count'] = (int) ($r['app_count'] ?? 0);
        return $job;
    }, $rows);
}

/** Admin approves / declines a sponsor job. Declining requires a note. Notifies the sponsor. */
function sponsor_job_review(int $jobId, string $status, string $adminNote, int $adminId): array
{
    sponsor_jobs_ensure_schema();
    if (!in_array($status, ['approved', 'declined'], true)) json(['error' => 'Invalid status.'], 422);
    if ($status === 'declined' && trim($adminNote) === '') json(['error' => 'A reason is required when declining a job.'], 422);
    $job = sponsor_job_row($jobId);
    if (!$job) json(['error' => 'Job not found.'], 404);
    db()->prepare('UPDATE sponsor_jobs SET status = ?, admin_note = ?, reviewed_by_user_id = ?, reviewed_at = NOW() WHERE id = ?')
        ->execute([$status, mb_substr($adminNote, 0, 2000) ?: null, $adminId, $jobId]);
    $sponsorUid = (int) $job['sponsor_user_id'];
    $title = (string) $job['title'];
    $body = $status === 'approved'
        ? 'Your job "' . $title . '" is approved and is now visible to eligible students.'
        : 'Your job "' . $title . '" was not approved.' . ($adminNote !== '' ? "\n\nNote: $adminNote" : '');
    if (function_exists('ecosystem_notify_user')) ecosystem_notify_user($sponsorUid, 'Update on your posted job', $body);
    // In-app bell notification for the sponsor (per-user targeted).
    try { new_school_add_notification(null, 'sponsor', 'job_review', $status === 'approved' ? 'Your job is approved 🎉' : 'Your job needs changes', $body, ['job_id' => $jobId], $sponsorUid); }
    catch (Throwable $e) { if (app_debug()) error_log('sponsor_job_review notify: ' . $e->getMessage()); }
    return sponsor_jobs_all();
}

/* ==================== Ecosystem accounts (sponsor / partner / media / volunteer) ==================== */

/** Live challenge impact counters shared by sponsor + media dashboards. */
function challenge_impact_stats(): array
{
    $pdo = db();
    $c = static fn(string $sql): int => (int) $pdo->query($sql)->fetchColumn();
    return [
        'students' => $c('SELECT COUNT(*) FROM new_school_students'),
        'schools' => $c('SELECT COUNT(*) FROM new_school_schools'),
        'teachers' => $c('SELECT COUNT(*) FROM new_school_teachers'),
        'businesses' => $c("SELECT COUNT(DISTINCT LOWER(TRIM(business_name))) FROM new_school_business_interviews WHERE business_name <> ''"),
        'interviews' => $c('SELECT COUNT(*) FROM new_school_business_interviews'),
        'solutions' => $c("SELECT COUNT(*) FROM new_school_submissions WHERE status IN ('submitted','approved','winner')"),
        'problems' => $c("SELECT COUNT(DISTINCT LOWER(TRIM(main_challenge))) FROM new_school_business_interviews WHERE main_challenge <> ''"),
        'scholarships' => (function () { try { return (int) db()->query('SELECT COUNT(DISTINCT student_id) FROM new_school_scholarship_answers WHERE completed_at IS NOT NULL')->fetchColumn(); } catch (\Throwable $e) { return 0; } })(),
    ];
}

/** The ecosystem roles that share the generic account model. */
function ecosystem_roles(): array { return ['sponsor', 'partner', 'media', 'volunteer']; }

/** Self-healing schema for the shared ecosystem_accounts table. */
function ecosystem_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    db()->exec(
        "CREATE TABLE IF NOT EXISTS ecosystem_accounts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL UNIQUE,
            role VARCHAR(20) NOT NULL,
            org_name VARCHAR(160) NOT NULL,
            contact_name VARCHAR(120) DEFAULT NULL,
            contact_phone VARCHAR(40) DEFAULT NULL,
            website VARCHAR(255) DEFAULT NULL,
            about TEXT DEFAULT NULL,
            details TEXT DEFAULT NULL,
            referral_code VARCHAR(24) DEFAULT NULL,
            referred_by_code VARCHAR(24) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_eco_role (role),
            INDEX idx_eco_refby (referred_by_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    // Admin-controlled flag: is this account's logo shown on the public /partner page?
    try {
        $has = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ecosystem_accounts' AND COLUMN_NAME = 'public_listed'")->fetchColumn();
        if ((int) $has === 0) db()->exec("ALTER TABLE ecosystem_accounts ADD COLUMN public_listed TINYINT(1) NOT NULL DEFAULT 0");
    } catch (Throwable $e) { if (app_debug()) error_log('eco public_listed: ' . $e->getMessage()); }
    $ready = true;
}

/** Require a signed-in account of the given ecosystem role (admins allowed). */
function require_ecosystem(string $role): array
{
    $u = require_login();
    if ((string) $u['role'] !== $role && !in_array((string) $u['role'], ['admin', 'super_admin'], true)) {
        json(['error' => ucfirst($role) . ' account required.'], 403);
    }
    return $u;
}

/** Ecosystem account row for a user id, with details decoded (or null). */
function ecosystem_account_for_user(int $userId): ?array
{
    ecosystem_ensure_schema();
    $stmt = db()->prepare('SELECT * FROM ecosystem_accounts WHERE user_id = ? LIMIT 1');
    $stmt->execute([$userId]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $row['details'] = !empty($row['details']) ? (json_decode((string) $row['details'], true) ?: []) : [];
    return $row;
}

function ecosystem_generate_ref_code(): string
{
    return strtoupper(substr(bin2hex(random_bytes(6)), 0, 8));
}

/** Extract the role-specific detail fields from a request body. */
function ecosystem_details_from_body(string $role, array $b): array
{
    $s = static fn(string $k, int $max = 120): string => mb_substr(trim((string) field($b, $k)), 0, $max);
    switch ($role) {
        case 'sponsor':   return ['tier' => $s('tier', 60), 'recognition_level' => $s('recognition_level', 60), 'logo_url' => $s('logo_url', 400)];
        case 'partner':   return ['partner_type' => $s('partner_type', 60), 'logo_url' => $s('logo_url', 400)];
        case 'media':     return ['outlet' => $s('outlet', 120), 'beat' => $s('beat', 120)];
        case 'volunteer': return ['volunteer_type' => $s('volunteer_type', 60), 'areas' => $s('areas', 200), 'availability' => $s('availability', 120)];
    }
    return [];
}

/** Self-register (or re-register) an ecosystem account; returns the sanitized user. */
function ecosystem_register(string $role, array $b): array
{
    if (!in_array($role, ecosystem_roles(), true)) json(['error' => 'Unknown account type.'], 404);
    roles_ensure_enum();
    ecosystem_ensure_schema();

    $fullName = trim((string) (field($b, 'full_name') ?: field($b, 'contact_name')));
    $email = require_email(field($b, 'email'));
    $pass = (string) field($b, 'password');
    $org = trim((string) (field($b, 'org_name') ?: field($b, 'organization')));
    if ($org === '') $org = $fullName; // volunteers may register as individuals
    if (mb_strlen($fullName) < 3) json(['error' => 'Your name is required (at least 3 characters).'], 422);
    if ($role !== 'volunteer' && trim((string) field($b, 'org_name')) === '') json(['error' => 'Organization name is required.'], 422);
    assert_password_strength($pass);

    $user = new_school_upsert_user_account($fullName, $email, $pass, $role);
    $details = ecosystem_details_from_body($role, $b);
    $existing = ecosystem_account_for_user((int) $user['id']);
    $code = $existing['referral_code'] ?? ecosystem_generate_ref_code();
    $refBy = mb_substr(trim((string) field($b, 'ref')), 0, 24) ?: null;

    db()->prepare(
        'INSERT INTO ecosystem_accounts (user_id, role, org_name, contact_name, contact_phone, website, about, details, referral_code, referred_by_code)
         VALUES (?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE role=VALUES(role), org_name=VALUES(org_name), contact_name=VALUES(contact_name),
             contact_phone=VALUES(contact_phone), website=VALUES(website), about=VALUES(about),
             details=VALUES(details), updated_at=NOW()'
    )->execute([
        (int) $user['id'], $role, mb_substr($org, 0, 160), mb_substr($fullName, 0, 120),
        mb_substr(trim((string) field($b, 'contact_phone')), 0, 40) ?: null,
        mb_substr(trim((string) field($b, 'website')), 0, 255) ?: null,
        mb_substr(trim((string) field($b, 'about')), 0, 2000) ?: null,
        json_encode($details), $code, $refBy,
    ]);
    attribute_referral((int) $user['id'], $refBy); // partner-referral attribution (users.referred_by_code)
    return login_user($user);
}

/** Update the signed-in ecosystem account's editable profile. */
function ecosystem_profile_save(array $user, string $role, array $b): void
{
    ecosystem_ensure_schema();
    $org = trim((string) field($b, 'org_name')) ?: (string) $user['full_name'];
    db()->prepare(
        'UPDATE ecosystem_accounts SET org_name=?, contact_name=?, contact_phone=?, website=?, about=?, details=?, updated_at=NOW() WHERE user_id=?'
    )->execute([
        mb_substr($org, 0, 160),
        mb_substr(trim((string) field($b, 'contact_name')), 0, 120) ?: null,
        mb_substr(trim((string) field($b, 'contact_phone')), 0, 40) ?: null,
        mb_substr(trim((string) field($b, 'website')), 0, 255) ?: null,
        mb_substr(trim((string) field($b, 'about')), 0, 2000) ?: null,
        json_encode(ecosystem_details_from_body($role, $b)),
        (int) $user['id'],
    ]);
}

/** Role-specific dashboard payload for an ecosystem account. */
function ecosystem_dashboard_payload(string $role, array $user): array
{
    $acc = ecosystem_account_for_user((int) $user['id']);
    $profile = $acc ? [
        'org_name' => $acc['org_name'],
        'contact_name' => $acc['contact_name'],
        'contact_phone' => $acc['contact_phone'],
        'website' => $acc['website'],
        'about' => $acc['about'],
        'details' => $acc['details'] ?: (object) [],
    ] : null;
    $out = ['role' => $role, 'profile' => $profile, 'status' => (string) ($user['approval_status'] ?? 'pending')];

    if ($role === 'sponsor' || $role === 'media') {
        $out['impact'] = challenge_impact_stats();
    }
    if ($role === 'sponsor') {
        $out['ceremony'] = ns_award_ceremony();
        $out['reports'] = [
            ['label' => 'Founding Sponsor Kit (PDF)', 'url' => '/docs/founding_sponsor_kit.pdf'],
            ['label' => 'Sponsor Media Kit (PDF)', 'url' => '/docs/founding_sponsor_media_kit.pdf'],
        ];
        // The sponsor's own posted jobs (with live application counts) drive the
        // "Post a Job" / "Applications" tabs and their badges.
        $out['job_posts'] = sponsor_jobs_for_sponsor((int) $user['id']);
    }
    if ($role === 'media') {
        $out['presskit'] = [
            ['label' => 'Media Kit 2026 (PDF)', 'url' => '/docs/leave_it_better_media_kit_2026.pdf'],
            ['label' => 'General Media Kit (PDF)', 'url' => '/docs/media_kit.pdf'],
            ['label' => 'Program One-Pager (PDF)', 'url' => '/docs/new_school_functionality.pdf'],
        ];
    }
    if ($role === 'partner') {
        $code = (string) ($acc['referral_code'] ?? '');
        $bd = ecosystem_referral_breakdown($code);
        $out['referral'] = ['code' => $code, 'count' => $bd['total'], 'by_role' => $bd['by_role'], 'list' => ecosystem_referral_list($code)];
        $out['toolkit'] = [
            ['label' => 'Partnership Kit (PDF)', 'url' => '/docs/partnership_kit.pdf'],
            ['label' => 'Program One-Pager (PDF)', 'url' => '/docs/new_school_functionality.pdf'],
        ];
        $out['marketing'] = [
            ['label' => 'Program Logo Pack', 'url' => '/docs/founding_sponsor_kit.pdf'],
            ['label' => 'Social Media Kit', 'url' => '/docs/founding_sponsor_media_kit.pdf'],
        ];
    }
    // Shared ecosystem features (all roles): admin-issued documents, the account's
    // own requests, and announcements targeted to this role.
    $out['documents'] = ecosystem_documents_for_user((int) $user['id']);
    $out['requests'] = ecosystem_requests_for_user((int) $user['id']);
    $out['announcements'] = ecosystem_announcements_for_role($role);
    $out['assignments'] = ecosystem_assignments_for_user((int) $user['id']);
    $out['messages_unread'] = ecosystem_messages_unread((int) $user['id'], 'user');
    return $out;
}

/* ---- Shared ecosystem features: uploads, documents, requests, announcements ---- */

/**
 * Store an uploaded file (images always; PDFs when $allowDocs). Returns its URL or sends a 422/500.
 *
 * Images go through images_store_upload() (api/images.php): a descriptive file name taken from the
 * name the file was uploaded with (or $opts['name']), automatic optimization into WebP with
 * responsive copies, a private copy of the original, and a row in the Image Library so alt text,
 * caption and credit can be filled in. Documents keep the old behaviour.
 */
function media_store_uploaded_file(string $fieldName = 'file', bool $allowDocs = false, array $opts = []): string
{
    if (empty($_FILES[$fieldName]) || ($_FILES[$fieldName]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json(['error' => 'No file uploaded.'], 422);
    }
    $f = $_FILES[$fieldName];
    if ($f['size'] > 12 * 1024 * 1024) json(['error' => 'File must be 12MB or smaller.'], 422);
    $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if ($allowDocs) $allowed['application/pdf'] = 'pdf';
    $mime = function_exists('mime_content_type') ? mime_content_type($f['tmp_name']) : ($f['type'] ?? '');
    if (!isset($allowed[$mime])) json(['error' => $allowDocs ? 'Only PDF, JPG, PNG or WebP files are allowed.' : 'Only JPG, PNG or WebP images are allowed.'], 422);

    if ($mime !== 'application/pdf') {
        $u = function_exists('current_user') ? current_user() : null;
        $row = images_store_upload($f, $opts + ['user_id' => $u['id'] ?? null]);
        return (string) $row['url'];
    }

    $dir = __DIR__ . '/uploads/media';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) json(['error' => 'Could not create upload directory.'], 500);
    $name = 'media-' . bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) json(['error' => 'Failed to save the uploaded file.'], 500);
    return '/api/uploads/media/' . $name;
}

function ecosystem_shared_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS ecosystem_documents (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, role VARCHAR(20) NOT NULL,
        doc_type VARCHAR(40) NOT NULL DEFAULT 'document', label VARCHAR(160) NOT NULL, file_url VARCHAR(400) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_ecodoc_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ecosystem_requests (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, role VARCHAR(20) NOT NULL, req_type VARCHAR(30) NOT NULL,
        message TEXT DEFAULT NULL, status VARCHAR(16) NOT NULL DEFAULT 'pending', admin_note TEXT DEFAULT NULL,
        reviewed_by_user_id INT DEFAULT NULL, reviewed_at TIMESTAMP NULL DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_ecoreq_user (user_id), INDEX idx_ecoreq_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ecosystem_announcements (
        id INT AUTO_INCREMENT PRIMARY KEY, audience VARCHAR(20) NOT NULL DEFAULT 'all', title VARCHAR(180) NOT NULL,
        body TEXT DEFAULT NULL, media_url VARCHAR(300) DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_ecoann_aud (audience)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Self-heal: add media_url to an existing announcements table.
    try {
        if ((int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ecosystem_announcements' AND COLUMN_NAME = 'media_url'")->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE ecosystem_announcements ADD COLUMN media_url VARCHAR(300) DEFAULT NULL');
        }
    } catch (Throwable $e) { if (app_debug()) error_log('announcement media_url: ' . $e->getMessage()); }
    // Direct 1:1 message thread between the admin team and an ecosystem account.
    $pdo->exec("CREATE TABLE IF NOT EXISTS ecosystem_messages (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, sender VARCHAR(10) NOT NULL,
        body TEXT NOT NULL, read_by_admin TINYINT NOT NULL DEFAULT 0, read_by_user TINYINT NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_ecomsg_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Admin-created assignments handed to a specific ecosystem account (e.g. assign a
    // volunteer to an event / a student mentoring slot). Feature C.
    $pdo->exec("CREATE TABLE IF NOT EXISTS ecosystem_assignments (
        id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, role VARCHAR(20) NOT NULL,
        title VARCHAR(180) NOT NULL, detail TEXT DEFAULT NULL, assign_date DATE NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'active',
        volunteer_note TEXT DEFAULT NULL, responded_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_ecoassign_user (user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    // Self-heal: add the volunteer-response columns to an existing table.
    $addCol = static function (string $col, string $def) use ($pdo): void {
        $c = $pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'ecosystem_assignments' AND column_name = ? LIMIT 1");
        $c->execute([$col]);
        if (!$c->fetchColumn()) $pdo->exec("ALTER TABLE ecosystem_assignments ADD COLUMN $col $def");
    };
    $addCol('volunteer_note', 'TEXT DEFAULT NULL');
    $addCol('responded_at', 'TIMESTAMP NULL DEFAULT NULL');
    $ready = true;
}

/** Assignments shown on an ecosystem account's dashboard. */
function ecosystem_assignments_for_user(int $userId): array
{
    ecosystem_shared_ensure_schema();
    $s = db()->prepare('SELECT id, title, detail, assign_date, status, volunteer_note, UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(responded_at) AS responded_ts FROM ecosystem_assignments WHERE user_id = ? ORDER BY (status = "active") DESC, assign_date IS NULL, assign_date ASC, created_at DESC');
    $s->execute([$userId]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'title' => (string) $r['title'], 'detail' => (string) ($r['detail'] ?? ''),
        'assign_date' => $r['assign_date'], 'status' => (string) $r['status'],
        'volunteer_note' => (string) ($r['volunteer_note'] ?? ''),
        'created_ts' => (int) $r['created_ts'], 'responded_ts' => (int) ($r['responded_ts'] ?? 0),
    ], $s->fetchAll());
}

function ecosystem_assignment_add(int $userId, string $role, string $title, string $detail, ?string $date): void
{
    ecosystem_shared_ensure_schema();
    $d = ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : null;
    db()->prepare('INSERT INTO ecosystem_assignments (user_id, role, title, detail, assign_date) VALUES (?,?,?,?,?)')
        ->execute([$userId, mb_substr($role, 0, 20), mb_substr($title, 0, 180), mb_substr($detail, 0, 2000) ?: null, $d]);
    // Let the volunteer/org know they have a new assignment.
    ecosystem_notify_user($userId, 'New assignment: ' . mb_substr($title, 0, 120), $detail);
}

function ecosystem_assignment_set_status(int $id, string $status): void
{
    ecosystem_shared_ensure_schema();
    // active = awaiting the volunteer; accepted/declined = their response; completed/cancelled = closed.
    if (!in_array($status, ['active', 'accepted', 'declined', 'completed', 'cancelled'], true)) json(['error' => 'Invalid status.'], 422);
    db()->prepare('UPDATE ecosystem_assignments SET status = ? WHERE id = ?')->execute([$status, $id]);
}

function ecosystem_assignment_delete(int $id): void
{
    ecosystem_shared_ensure_schema();
    db()->prepare('DELETE FROM ecosystem_assignments WHERE id = ?')->execute([$id]);
}

/**
 * Two-way assignments: the volunteer (owner) responds to an assignment handed to
 * them — accept, decline (with optional reason), or mark complete. The admin is
 * notified of the response. Returns the account's refreshed assignment list.
 */
function ecosystem_assignment_respond(int $userId, int $id, string $action, string $note = ''): array
{
    ecosystem_shared_ensure_schema();
    $s = db()->prepare('SELECT id, title, status FROM ecosystem_assignments WHERE id = ? AND user_id = ? LIMIT 1');
    $s->execute([$id, $userId]);
    $a = $s->fetch();
    if (!$a) json(['error' => 'Assignment not found.'], 404);
    $cur = (string) $a['status'];
    $map = ['accept' => 'accepted', 'decline' => 'declined', 'complete' => 'completed'];
    if (!isset($map[$action])) json(['error' => 'Choose accept, decline, or complete.'], 422);
    $new = $map[$action];
    // Only sensible transitions: respond to an open one; complete one you accepted.
    if (in_array($cur, ['cancelled', 'completed'], true)) json(['error' => 'This assignment is already closed.'], 409);
    if ($action === 'complete' && $cur !== 'accepted' && $cur !== 'active') json(['error' => 'Accept the assignment before marking it complete.'], 409);
    db()->prepare('UPDATE ecosystem_assignments SET status = ?, volunteer_note = CASE WHEN ? <> "" THEN ? ELSE volunteer_note END, responded_at = NOW() WHERE id = ?')
        ->execute([$new, $note, mb_substr($note, 0, 2000), $id]);
    // Tell the admins how the volunteer responded.
    if (function_exists('notify')) {
        $label = ['accepted' => 'accepted', 'declined' => 'declined', 'completed' => 'marked complete'][$new] ?? $new;
        notify('Assignment ' . $label, 'A volunteer has ' . $label . ' the assignment "' . (string) $a['title'] . '".' . ($note !== '' ? "\n\nNote: " . $note : ''));
    }
    return ecosystem_assignments_for_user($userId);
}

/* ---- Direct messaging: admin ⇄ ecosystem account (one thread per account) ---- */

/** The full message thread for an account, oldest first. */
function ecosystem_messages_for_user(int $userId): array
{
    ecosystem_shared_ensure_schema();
    $s = db()->prepare('SELECT id, sender, body, UNIX_TIMESTAMP(created_at) AS created_ts FROM ecosystem_messages WHERE user_id = ? ORDER BY created_at ASC, id ASC');
    $s->execute([$userId]);
    return array_map(static fn(array $r): array => [
        'id' => (int) $r['id'], 'sender' => (string) $r['sender'], 'body' => (string) $r['body'], 'created_ts' => (int) $r['created_ts'],
    ], $s->fetchAll());
}

/** Unread messages for one side ('admin' reads user-sent; 'user' reads admin-sent). */
function ecosystem_messages_unread(int $userId, string $reader): int
{
    ecosystem_shared_ensure_schema();
    $col = $reader === 'admin' ? 'read_by_admin' : 'read_by_user';
    $other = $reader === 'admin' ? 'user' : 'admin';
    $s = db()->prepare("SELECT COUNT(*) FROM ecosystem_messages WHERE user_id = ? AND sender = ? AND $col = 0");
    $s->execute([$userId, $other]);
    return (int) $s->fetchColumn();
}

/** Mark the thread read for one side (called when they open it). */
function ecosystem_messages_mark_read(int $userId, string $reader): void
{
    ecosystem_shared_ensure_schema();
    $col = $reader === 'admin' ? 'read_by_admin' : 'read_by_user';
    db()->prepare("UPDATE ecosystem_messages SET $col = 1 WHERE user_id = ?")->execute([$userId]);
}

/**
 * Unified admin "Team Inbox": every user who has a 1:1 team-message thread
 * (ecosystem_messages is keyed on user_id and role-agnostic, so this covers
 * sponsor/partner/media/volunteer AND the generic team/messages channel used by
 * business/member/fellow). Newest / most-unread first.
 */
function team_message_threads(): array
{
    ecosystem_shared_ensure_schema();
    $rows = db()->query(
        "SELECT m.user_id,
                COUNT(*) AS total,
                SUM(CASE WHEN m.sender = 'user' AND m.read_by_admin = 0 THEN 1 ELSE 0 END) AS unread,
                MAX(UNIX_TIMESTAMP(m.created_at)) AS last_ts,
                u.full_name, u.email, u.role
         FROM ecosystem_messages m
         JOIN users u ON u.id = m.user_id
         GROUP BY m.user_id, u.full_name, u.email, u.role
         ORDER BY unread DESC, last_ts DESC"
    )->fetchAll() ?: [];
    return array_map(static fn(array $r): array => [
        'user_id'   => (int) $r['user_id'],
        'full_name' => (string) ($r['full_name'] ?? ''),
        'email'     => (string) ($r['email'] ?? ''),
        'role'      => (string) ($r['role'] ?? ''),
        'unread'    => (int) $r['unread'],
        'total'     => (int) $r['total'],
        'last_ts'   => (int) $r['last_ts'],
    ], $rows);
}

/** Post a message from 'admin' or 'user'; notifies the other side. */
function ecosystem_send_message(int $userId, string $sender, string $body): array
{
    ecosystem_shared_ensure_schema();
    $body = trim($body);
    if ($body === '') json(['error' => 'Please type a message first.'], 422);
    $sender = $sender === 'admin' ? 'admin' : 'user';
    // The sender has implicitly seen their own message.
    $ra = $sender === 'admin' ? 1 : 0;
    $ru = $sender === 'user' ? 1 : 0;
    db()->prepare('INSERT INTO ecosystem_messages (user_id, sender, body, read_by_admin, read_by_user) VALUES (?,?,?,?,?)')
        ->execute([$userId, $sender, mb_substr($body, 0, 4000), $ra, $ru]);
    if ($sender === 'admin') {
        if (function_exists('ecosystem_notify_user')) ecosystem_notify_user($userId, 'New message from the program team', $body);
    } else {
        if (function_exists('notify')) notify('New message from an ecosystem account', $body);
    }
    return ecosystem_messages_for_user($userId);
}

/** Merge recognition stats (hours / events_supported / students_mentored) into an
 *  ecosystem account's details JSON. Feature B. */
function ecosystem_set_recognition(int $userId, array $stats): void
{
    ecosystem_ensure_schema();
    $acc = ecosystem_account_for_user($userId);
    if (!$acc) json(['error' => 'Account not found.'], 404);
    $details = is_array($acc['details']) ? $acc['details'] : [];
    foreach (['hours', 'events_supported', 'students_mentored'] as $k) {
        if (array_key_exists($k, $stats)) $details[$k] = max(0, (int) $stats[$k]);
    }
    db()->prepare('UPDATE ecosystem_accounts SET details = ?, updated_at = NOW() WHERE user_id = ?')
        ->execute([json_encode($details), $userId]);
}

/** Best-effort email to an ecosystem account's user (used for assignments + request replies). */
function ecosystem_notify_user(int $userId, string $subject, string $body): void
{
    try {
        $s = db()->prepare('SELECT full_name, email FROM users WHERE id = ? LIMIT 1');
        $s->execute([$userId]);
        $u = $s->fetch();
        if (!$u || empty($u['email'])) return;
        $name = (string) ($u['full_name'] ?: 'there');
        $text = "Hi $name,\n\n$body\n\nSign in to your dashboard to see the details.\n\n— FrantzCoutard.com";
        if (function_exists('mail_queue_enqueue')) {
            mail_queue_enqueue('notification', (string) $u['email'], $subject, $text);
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('ecosystem_notify_user: ' . $e->getMessage());
    }
}

function ecosystem_documents_for_user(int $userId): array
{
    ecosystem_shared_ensure_schema();
    $s = db()->prepare('SELECT id, doc_type, label, file_url, UNIX_TIMESTAMP(created_at) AS created_ts FROM ecosystem_documents WHERE user_id = ? ORDER BY created_at DESC');
    $s->execute([$userId]);
    return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'doc_type' => $r['doc_type'], 'label' => $r['label'], 'url' => $r['file_url'], 'created_ts' => (int) $r['created_ts']], $s->fetchAll());
}

function ecosystem_requests_for_user(int $userId): array
{
    ecosystem_shared_ensure_schema();
    $s = db()->prepare('SELECT id, req_type, message, status, admin_note, UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(reviewed_at) AS reviewed_ts FROM ecosystem_requests WHERE user_id = ? ORDER BY created_at DESC');
    $s->execute([$userId]);
    return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'req_type' => $r['req_type'], 'message' => (string) ($r['message'] ?? ''), 'status' => $r['status'], 'admin_note' => (string) ($r['admin_note'] ?? ''), 'created_ts' => (int) $r['created_ts'], 'reviewed_ts' => (int) ($r['reviewed_ts'] ?? 0)], $s->fetchAll());
}

/** Applicant reply to a "Needs Info" request: append their answer to the message
 *  and return it to the admin queue (status back to pending). */
function ecosystem_request_reply(int $userId, int $reqId, string $reply): array
{
    ecosystem_shared_ensure_schema();
    $reply = trim($reply);
    if ($reply === '') json(['error' => 'Please type your reply first.'], 422);
    $s = db()->prepare('SELECT message FROM ecosystem_requests WHERE id = ? AND user_id = ? LIMIT 1');
    $s->execute([$reqId, $userId]);
    $r = $s->fetch();
    if (!$r) json(['error' => 'Request not found.'], 404);
    $newMsg = trim((string) ($r['message'] ?? '')) . "\n\n[Applicant reply] " . mb_substr($reply, 0, 1500);
    db()->prepare("UPDATE ecosystem_requests SET message = ?, status = 'pending', reviewed_at = NULL WHERE id = ?")
        ->execute([mb_substr($newMsg, 0, 4000), $reqId]);
    return ecosystem_requests_for_user($userId);
}

/** Which request types each ecosystem role may raise. */
function ecosystem_request_type_allowed(string $role, string $type): bool
{
    $map = [
        'sponsor' => ['meeting', 'renewal', 'event'],
        'partner' => ['event', 'toolkit', 'refer'],
        'media' => ['interview', 'event', 'credentials'],
        'volunteer' => ['opportunity', 'event', 'availability'],
    ];
    return in_array($type, $map[$role] ?? [], true);
}

function ecosystem_create_request(array $user, string $role, array $b): array
{
    ecosystem_shared_ensure_schema();
    $type = (string) field($b, 'req_type');
    if (!ecosystem_request_type_allowed($role, $type)) json(['error' => 'Unknown request type.'], 422);
    db()->prepare('INSERT INTO ecosystem_requests (user_id, role, req_type, message) VALUES (?,?,?,?)')
        ->execute([(int) $user['id'], $role, $type, mb_substr(trim((string) field($b, 'message')), 0, 2000) ?: null]);
    if (function_exists('notify')) {
        $acc = ecosystem_account_for_user((int) $user['id']);
        notify('Ecosystem request: ' . $role . ' / ' . $type, (($acc['org_name'] ?? $user['full_name'])) . ' submitted a "' . $type . '" request for admin review.');
    }
    return ['requests' => ecosystem_requests_for_user((int) $user['id'])];
}

function ecosystem_announcements_for_role(string $role): array
{
    ecosystem_shared_ensure_schema();
    $s = db()->prepare("SELECT id, title, body, media_url, UNIX_TIMESTAMP(created_at) AS created_ts FROM ecosystem_announcements WHERE audience = 'all' OR audience = ? ORDER BY created_at DESC LIMIT 30");
    $s->execute([$role]);
    return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'title' => $r['title'], 'body' => (string) ($r['body'] ?? ''), 'media_url' => (string) ($r['media_url'] ?? ''), 'created_ts' => (int) $r['created_ts']], $s->fetchAll());
}

function ecosystem_set_logo(array $user, string $url): array
{
    ecosystem_shared_ensure_schema();
    $acc = ecosystem_account_for_user((int) $user['id']);
    if (!$acc) json(['error' => 'Account not found.'], 404);
    $details = is_array($acc['details']) ? $acc['details'] : [];
    $details['logo_url'] = $url;
    // A new/changed logo must be re-reviewed before it shows on the public page.
    db()->prepare('UPDATE ecosystem_accounts SET details = ?, public_listed = 0, updated_at = NOW() WHERE user_id = ?')->execute([json_encode($details), (int) $user['id']]);
    // Nudge an admin to review it for the public Partners page.
    if (in_array((string) ($acc['role'] ?? ''), ['partner', 'sponsor'], true)) {
        try {
            new_school_add_notification(
                null, 'admin', 'partner_logo_review',
                'Logo ready to review: ' . (string) ($acc['org_name'] ?? 'Partner'),
                'A ' . (string) $acc['role'] . ' uploaded a logo. Review it and list them on the public Partners page.',
                ['user_id' => (int) $user['id']]
            );
        } catch (Throwable $e) { if (app_debug()) error_log('logo review notify: ' . $e->getMessage()); }
    }
    return ['logo_url' => $url];
}

/** Partner referral totals broken down by the role of each referred account. */
/** Ensure users.referred_by_code exists — the single source of truth for partner-referral
 *  attribution across every role (ecosystem, business, community, …). Self-healing. */
function referral_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        $has = db()->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'referred_by_code'"
        )->fetchColumn();
        if ((int) $has === 0) {
            db()->exec("ALTER TABLE users ADD COLUMN referred_by_code VARCHAR(24) DEFAULT NULL AFTER role");
            db()->exec("CREATE INDEX idx_users_refby ON users (referred_by_code)");
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('referral_ensure_schema: ' . $e->getMessage());
    }
    $ready = true;
}

/** Self-heal the events table with the fields the home-page featured banner needs:
 *  an image, an optional description, and a "feature on home" flag. Idempotent. */
function events_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        $addCol = static function (string $col, string $def): void {
            $has = db()->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'events' AND COLUMN_NAME = " . db()->quote($col)
            )->fetchColumn();
            if ((int) $has === 0) db()->exec("ALTER TABLE events ADD COLUMN $col $def");
        };
        $addCol('image_url', "VARCHAR(255) DEFAULT NULL");
        $addCol('description', "TEXT DEFAULT NULL");
        $addCol('is_featured', "TINYINT(1) NOT NULL DEFAULT 0");
        $addCol('badge_label', "VARCHAR(60) DEFAULT NULL");
        $addCol('event_time', "VARCHAR(40) DEFAULT NULL");        // e.g. "6:00 PM"
        $addCol('end_date', "DATE DEFAULT NULL");                 // multi-day events
        $addCol('cta_label', "VARCHAR(60) DEFAULT NULL");         // banner button text
        $addCol('cta_url', "VARCHAR(255) DEFAULT NULL");          // banner button link
        $addCol('publish_at', "DATE DEFAULT NULL");               // show on home from this date (schedule)
        $addCol('video_url', "VARCHAR(255) DEFAULT NULL");        // YouTube/Vimeo or file url
        $addCol('gallery_images', "TEXT DEFAULT NULL");           // JSON array of extra image urls
        $addCol('accent', "VARCHAR(16) DEFAULT NULL");            // banner theme: gold|blue|green|purple
        $addCol('view_count', "INT NOT NULL DEFAULT 0");          // analytics: banner impressions
        $addCol('click_count', "INT NOT NULL DEFAULT 0");         // analytics: CTA clicks
        // Some deploys (db/update.sql) created `events` as latin1, so a title or
        // description with a curly quote/emoji would throw on INSERT and 500 the
        // save. Convert to utf8mb4 — but only when it isn't already, so we don't
        // rebuild the table on every request.
        $cs = db()->query(
            "SELECT ccsa.character_set_name FROM information_schema.TABLES t
             JOIN information_schema.COLLATION_CHARACTER_SET_APPLICABILITY ccsa ON ccsa.collation_name = t.table_collation
             WHERE t.table_schema = DATABASE() AND t.table_name = 'events' LIMIT 1"
        )->fetchColumn();
        if ($cs !== false && strtolower((string) $cs) !== 'utf8mb4') {
            db()->exec("ALTER TABLE events CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('events_ensure_schema: ' . $e->getMessage());
    }
    $ready = true;
}

/** Announce a freshly-featured event to every signed-in user via the unified
 *  notification bell (recipient_role 'all'). Best-effort — never breaks the save. */
function events_notify_featured(int $eventId, string $title): void
{
    try {
        new_school_add_notification(
            null, 'all', 'event_featured',
            'New event: ' . $title,
            'A new event has been announced. Tap to see the details and RSVP.',
            ['event_id' => $eventId]
        );
    } catch (Throwable $e) {
        if (app_debug()) error_log('events_notify_featured: ' . $e->getMessage());
    }
}

/* ==================== Student Fellow Operating Dashboard (CRM) ==================== */

/** Ordered sponsorship-pipeline stages (client brief §6, condensed for Phase 1). */
const FELLOW_STAGES = [
    'researching', 'qualified', 'contact_identified', 'outreach_ready', 'first_contact',
    'follow_up', 'response_received', 'interested', 'meeting_scheduled', 'proposal_sent',
    'negotiation', 'verbal_commitment', 'confirmed', 'paid', 'not_interested', 'no_response', 'closed_lost',
];
const FELLOW_PRIORITIES = ['unreviewed', 'researching', 'qualified', 'high', 'medium', 'low', 'not_fit'];
const FELLOW_ACTIVITY_TYPES = ['research', 'contact', 'email', 'call', 'linkedin', 'follow_up', 'meeting', 'proposal', 'note', 'stage', 'sponsor'];
const FELLOW_PROPOSAL_STATUSES = ['draft', 'submitted', 'approved', 'sent', 'under_review', 'accepted', 'declined'];
const FELLOW_MEETING_TYPES = ['phone', 'zoom', 'meet', 'in_person'];
const FELLOW_TEMPLATE_KINDS = ['email', 'call', 'linkedin', 'follow_up', 'meeting'];
const FELLOW_QUIZ_PASS = 80; // % needed to certify

/** Starter outreach scripts, seeded once so the Outreach tab is never empty.
 *  [kind, category, name, subject, body] — admin can edit or delete any of them. */
const FELLOW_DEFAULT_TEMPLATES = [
    ['email', 'First contact', 'First contact — local business', 'A local student challenge worth 2 minutes of your time',
        "Hi [First name],\n\nMy name is [Your name] and I am a Student Fellow with the Student Impact Challenge, a program of TrendCatch Gives Back Inc. (a registered 501(c)(3) nonprofit).\n\nStudents in [City] interview local business owners, find a real problem in their community, and build a solution for it. Last season students produced [number] solutions across [number] schools.\n\nWe are looking for local sponsors to fund the whole challenge — the scholarships, the school-impact grant, and the showcase night. Sponsorship starts at \$1,000.\n\nWould you have 15 minutes this week or next for a short call? I can send our one-page overview first if that is easier.\n\nThank you for your time,\n[Your name]\nStudent Fellow, Student Impact Challenge\n[Your phone] | [Your email]"],
    ['email', 'First contact', 'First contact — corporate / CSR contact', 'Sponsorship opportunity: Student Impact Challenge ([City])',
        "Dear [First name],\n\nI am [Your name], a Student Fellow with the Student Impact Challenge — a 501(c)(3) program that puts students in front of real local businesses to solve real community problems.\n\nI am reaching out because [Company] already supports [their cause / youth / education] in [City], and our sponsors fund the entire program rather than a single student: scholarships for winning students, a school-impact grant, educator recognition, and the infrastructure to run the challenge across the region.\n\nSponsorship levels run from Community (\$1,000) to Presenting (\$25,000), each with a defined package of recognition.\n\nMay I send our sponsor prospectus, or would a 20-minute call be easier?\n\nWith appreciation,\n[Your name]\nStudent Fellow, Student Impact Challenge\n[Your phone] | [Your email]"],
    ['follow_up', 'Follow-up', 'Follow-up 1 — gentle nudge (4-5 days later)', 'Following up: Student Impact Challenge',
        "Hi [First name],\n\nJust floating my note back to the top of your inbox in case it got buried — completely understand how busy things get.\n\nThe short version: local students solve real problems for local businesses, and sponsors fund the whole challenge. I would love 15 minutes to show you what the students produced last season.\n\nIs there a better day or time to reach you?\n\nThank you,\n[Your name]"],
    ['follow_up', 'Follow-up', 'Follow-up 2 — add value (10 days later)', 'One student project I thought you would like',
        "Hi [First name],\n\nRather than chase you, I thought I would just show you the work.\n\n[One or two sentences about a real student solution relevant to their industry.]\n\nThat is what sponsorship funds — not one student, but every student who gets to do this.\n\nIf the timing is not right this season, tell me and I will follow up later in the year. No hard feelings at all.\n\nBest,\n[Your name]"],
    ['follow_up', 'Follow-up', 'Follow-up 3 — polite close-out', 'Closing the loop',
        "Hi [First name],\n\nI do not want to keep filling your inbox, so this is my last note for now.\n\nIf sponsoring the Student Impact Challenge is something you would like to revisit, just reply to this email any time and I will pick it straight up.\n\nThank you for reading — and for everything [Company] already does in [City].\n\nWarm regards,\n[Your name]"],
    ['email', 'Meeting', 'Thank you after a meeting', 'Thank you — and the next step',
        "Hi [First name],\n\nThank you for your time today — I really enjoyed hearing about [something specific they said].\n\nAs discussed, I am attaching [the prospectus / the sponsorship levels]. To recap the next step: [what you agreed, with a date].\n\nIf anything else comes up before then, my number is [Your phone].\n\nThank you again,\n[Your name]"],
    ['call', 'Phone script', 'Cold call script — first call', null,
        "OPEN (10 seconds)\n\"Hi, my name is [Your name], I am a Student Fellow with the Student Impact Challenge here in [City]. Is [contact name] available? … Is now an okay moment, or should I call back?\"\n\nWHY YOU ARE CALLING (20 seconds)\n\"We are a 501(c)(3) program where local students interview business owners, find a real community problem, and build a solution for it. We are looking for local sponsors to fund the whole challenge this season.\"\n\nTHE ASK\n\"Could I send you a one-page overview and book 15 minutes with you next week?\"\n\nIF THEY SAY \"send me an email\"\n\"Of course — what is the best address? I will send it today and follow up on [day].\"\n\nIF THEY SAY \"not interested\"\n\"Completely understood. May I ask — is it the timing, or is community sponsorship just not a fit right now?\" (Then thank them and log it.)\n\nALWAYS: log the call and set your next follow-up date before you dial the next one."],
    ['call', 'Phone script', 'Getting past the front desk', null,
        "\"Hi, I hope you are well. I am [Your name] with the Student Impact Challenge, a local student nonprofit program. I am trying to reach whoever handles community sponsorships or donations — would that be you, or could you point me to the right person?\"\n\nIf they ask what it is about:\n\"Local students solve real problems for local businesses, and we are inviting sponsors for this season. It is a 15-minute conversation, not a long pitch.\"\n\nIf the person is unavailable:\n\"No problem — what is the best time of day to reach them? And is there an email I can send a one-page overview to in the meantime?\"\n\nAlways say thank you and use their name if they give it."],
    ['linkedin', 'LinkedIn', 'LinkedIn connection request (short)', null,
        "Hi [First name] — I am a Student Fellow with the Student Impact Challenge, a 501(c)(3) program in [City] where students solve real problems for local businesses. I would love to connect and share what our students built this season."],
    ['linkedin', 'LinkedIn', 'LinkedIn message after connecting', null,
        "Thank you for connecting, [First name]!\n\nQuick context: our students interview local business owners, find a real community problem and build a solution for it. Sponsors fund the whole challenge — scholarships, the school-impact grant and the showcase night — starting at \$1,000.\n\nWould you be open to a 15-minute call, or should I send the one-page overview first?\n\n— [Your name]"],
    ['meeting', 'Meeting', 'Meeting request — 15 minutes', 'Would 15 minutes work?',
        "Hi [First name],\n\nWould [day] at [time] or [day] at [time] work for a 15-minute call? If neither fits, send me any two slots that do and I will make them work.\n\nI will keep it to three things: what the students actually build, what sponsorship funds, and what recognition [Company] receives.\n\nThank you,\n[Your name]\n[Your phone]"],
];

/** Starter certification questions on the process every Fellow must know.
 *  [question, options, correct index] — admin can edit, delete or add more. */
const FELLOW_DEFAULT_QUIZ = [
    ['What do sponsors of the Student Impact Challenge actually fund?', ['One individual student they choose', 'The entire challenge — scholarships, the school-impact grant, recognition and the events', 'Only the showcase night', 'Nothing — sponsorship is symbolic'], 1],
    ['You find a company in the system that is already assigned to another Fellow. What do you do?', ['Contact them anyway — first to call wins', 'Add it again under a slightly different name', 'Do not contact them; pick a different prospect and tell your manager', 'Delete the other Fellow\'s record'], 2],
    ['When should you log a call or an email in the CRM?', ['At the end of the week from memory', 'Straight away, right after it happens', 'Only if the answer was positive', 'Never — your manager can see your inbox'], 1],
    ['A prospect does not reply to your first email. What is the correct next step?', ['Give up and remove them', 'Call their personal mobile repeatedly', 'Set a follow-up for a few days later and send a polite nudge', 'Send the same email every day until they answer'], 2],
    ['Which materials may you send to a prospective sponsor?', ['Anything you design yourself', 'Only the approved items in the Materials tab', 'Screenshots of internal student records', 'Another sponsor\'s signed agreement'], 1],
    ['What does the pipeline stage "Verbal Commitment" mean?', ['Money has been received', 'They said yes but nothing is signed yet', 'They said no', 'You have not contacted them yet'], 1],
    ['Can you approve your own sponsorship proposal in the system?', ['Yes, if you are confident about it', 'No — you submit it and an admin approves it', 'Yes, if the amount is under $1,000', 'Only on the last day of the month'], 1],
    ['A business owner asks for a student\'s personal contact details. What do you do?', ['Share them — it helps the student', 'Never share them; route the request through the program\'s consent process', 'Share only the phone number', 'Ask the student privately and then share'], 1],
    ['What is the purpose of the end-of-day report?', ['To justify your hours', 'To tell your manager what you did, what got stuck and your plan — so you get help', 'It is optional paperwork nobody reads', 'To rank Fellows against each other'], 1],
    ['A prospect says the timing is wrong this season. The best response is to:', ['Argue that they should reconsider now', 'Mark them not interested and forget them', 'Thank them, ask when to check back, and set a follow-up for that date', 'Contact their competitor and mention their refusal'], 2],
    ['Which of these is the correct order of the sponsorship journey?', ['Proposal → research → first contact → confirmed', 'Research → find the right person → outreach and follow-up → proposal → confirmed', 'First contact → research → confirmed → proposal', 'Confirmed → proposal → research'], 1],
    ['When you write to a prospect using an approved template, you should:', ['Send it word-for-word with the placeholders still in it', 'Personalize the name, company and details before sending', 'Rewrite the whole thing in your own style each time', 'Send it to many companies at once as one group email'], 1],
];

/** A Fellow's certification status from their exam attempts. */
function fellow_cert_status(int $fellowId): array
{
    fellow_ops_ensure_schema();
    $s = db()->prepare('SELECT MAX(passed) AS ever_passed, MAX(score) AS best, COUNT(*) AS attempts FROM fellow_quiz_attempts WHERE fellow_user_id = ?');
    $s->execute([$fellowId]);
    $r = $s->fetch() ?: [];
    $attempts = (int) ($r['attempts'] ?? 0);
    $status = 'Training';
    if ($attempts > 0) $status = ((int) ($r['ever_passed'] ?? 0) === 1) ? 'Certified' : 'Needs Retraining';
    return ['status' => $status, 'best' => (int) ($r['best'] ?? 0), 'attempts' => $attempts, 'pass' => FELLOW_QUIZ_PASS];
}

/** Self-healing schema for the Fellow CRM (orgs, contacts, activities, tasks, follow-ups, targets). */
function fellow_ops_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_orgs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            fellow_user_id INT DEFAULT NULL,
            created_by_user_id INT DEFAULT NULL,
            name VARCHAR(200) NOT NULL,
            website VARCHAR(255) DEFAULT NULL,
            industry VARCHAR(120) DEFAULT NULL,
            category VARCHAR(80) DEFAULT NULL,
            org_type VARCHAR(80) DEFAULT NULL,
            location VARCHAR(160) DEFAULT NULL,
            territory VARCHAR(120) DEFAULT NULL,
            priority VARCHAR(20) NOT NULL DEFAULT 'unreviewed',
            stage VARCHAR(30) NOT NULL DEFAULT 'researching',
            est_value INT NOT NULL DEFAULT 0,
            fit_notes TEXT DEFAULT NULL,
            internal_notes TEXT DEFAULT NULL,
            name_key VARCHAR(200) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_fo_fellow (fellow_user_id), INDEX idx_fo_stage (stage), INDEX idx_fo_key (name_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_contacts (
            id INT AUTO_INCREMENT PRIMARY KEY, org_id INT NOT NULL,
            name VARCHAR(160) NOT NULL, title VARCHAR(160) DEFAULT NULL, email VARCHAR(160) DEFAULT NULL,
            phone VARCHAR(60) DEFAULT NULL, linkedin VARCHAR(255) DEFAULT NULL, is_primary TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_fc_org (org_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_activities (
            id INT AUTO_INCREMENT PRIMARY KEY, fellow_user_id INT NOT NULL, org_id INT DEFAULT NULL,
            type VARCHAR(20) NOT NULL, detail VARCHAR(500) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_fa_fellow (fellow_user_id, created_at), INDEX idx_fa_org (org_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_tasks (
            id INT AUTO_INCREMENT PRIMARY KEY, fellow_user_id INT NOT NULL, assigned_by_user_id INT DEFAULT NULL,
            title VARCHAR(200) NOT NULL, instructions TEXT DEFAULT NULL, org_id INT DEFAULT NULL,
            due_date DATE DEFAULT NULL, priority VARCHAR(20) NOT NULL DEFAULT 'medium',
            status VARCHAR(20) NOT NULL DEFAULT 'not_started', notes TEXT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, completed_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_ft_fellow (fellow_user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_followups (
            id INT AUTO_INCREMENT PRIMARY KEY, org_id INT NOT NULL, fellow_user_id INT NOT NULL,
            due_date DATE NOT NULL, method VARCHAR(40) DEFAULT NULL, reason VARCHAR(255) DEFAULT NULL,
            notes TEXT DEFAULT NULL, status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, done_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_ffu_fellow (fellow_user_id, status, due_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Daily targets: row with fellow_user_id = 0 is the global default, any
        // other row overrides it for that Fellow. `id` must auto-increment —
        // without it the per-Fellow upsert has no id to supply and every save
        // either errors under strict mode or collides on id = 0.
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_targets (
            id INT AUTO_INCREMENT PRIMARY KEY, orgs INT NOT NULL DEFAULT 10, emails INT NOT NULL DEFAULT 10,
            calls INT NOT NULL DEFAULT 5, linkedin INT NOT NULL DEFAULT 5, follow_ups INT NOT NULL DEFAULT 10,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("INSERT IGNORE INTO fellow_targets (id) VALUES (1)");
        // Per-Fellow target overrides: 0 = the global default (row id=1).
        try {
            $has = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fellow_targets' AND COLUMN_NAME = 'fellow_user_id'")->fetchColumn();
            if ((int) $has === 0) {
                db()->exec("ALTER TABLE fellow_targets ADD COLUMN fellow_user_id INT NOT NULL DEFAULT 0");
                db()->exec("UPDATE fellow_targets SET fellow_user_id = 0 WHERE id = 1");
                db()->exec("ALTER TABLE fellow_targets ADD UNIQUE KEY uniq_target_fellow (fellow_user_id)");
            }
        } catch (Throwable $e) { if (app_debug()) error_log('fellow_targets fellow_user_id: ' . $e->getMessage()); }
        // Existing installs were created before `id` auto-incremented; retrofit it
        // or per-Fellow targets silently overwrite each other on id = 0.
        try {
            $auto = db()->query("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fellow_targets' AND COLUMN_NAME = 'id'")->fetchColumn();
            if (stripos((string) $auto, 'auto_increment') === false) {
                // Any row that landed on id = 0 has to move before AUTO_INCREMENT.
                db()->exec("UPDATE fellow_targets SET id = (SELECT COALESCE(MAX(t.id),1) + 1 FROM (SELECT id FROM fellow_targets) t) WHERE id = 0");
                db()->exec("ALTER TABLE fellow_targets MODIFY id INT NOT NULL AUTO_INCREMENT");
            }
        } catch (Throwable $e) { if (app_debug()) error_log('fellow_targets id auto_increment: ' . $e->getMessage()); }
        // Admin-approved outreach templates (email / call scripts / LinkedIn / follow-up).
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_templates (
            id INT AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(20) NOT NULL DEFAULT 'email',
            category VARCHAR(80) DEFAULT NULL, name VARCHAR(160) NOT NULL, subject VARCHAR(240) DEFAULT NULL,
            body TEXT DEFAULT NULL, sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Admin-approved outreach/marketing materials Fellows use.
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_materials (
            id INT AUTO_INCREMENT PRIMARY KEY, category VARCHAR(80) NOT NULL DEFAULT 'Sponsor Materials',
            title VARCHAR(200) NOT NULL, description VARCHAR(400) DEFAULT NULL, url VARCHAR(500) DEFAULT NULL,
            sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Sponsorship proposals (with an admin approval workflow).
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_proposals (
            id INT AUTO_INCREMENT PRIMARY KEY, org_id INT NOT NULL, fellow_user_id INT NOT NULL,
            contact_name VARCHAR(160) DEFAULT NULL, amount INT NOT NULL DEFAULT 0, level VARCHAR(80) DEFAULT NULL,
            status VARCHAR(24) NOT NULL DEFAULT 'draft', notes TEXT DEFAULT NULL, admin_note VARCHAR(500) DEFAULT NULL,
            next_followup DATE DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_fp_fellow (fellow_user_id, status), INDEX idx_fp_org (org_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Meetings log.
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_meetings (
            id INT AUTO_INCREMENT PRIMARY KEY, org_id INT NOT NULL, fellow_user_id INT NOT NULL,
            contact_name VARCHAR(160) DEFAULT NULL, meeting_at DATETIME DEFAULT NULL, type VARCHAR(20) DEFAULT 'zoom',
            purpose VARCHAR(255) DEFAULT NULL, notes TEXT DEFAULT NULL, outcome VARCHAR(255) DEFAULT NULL,
            next_steps TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_fm_fellow (fellow_user_id), INDEX idx_fm_org (org_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // End-of-day reports (qualitative notes + a snapshot of the auto numbers).
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_reports (
            id INT AUTO_INCREMENT PRIMARY KEY, fellow_user_id INT NOT NULL, report_date DATE NOT NULL,
            numbers_json TEXT DEFAULT NULL, wins TEXT DEFAULT NULL, challenges TEXT DEFAULT NULL,
            help_needed TEXT DEFAULT NULL, plan TEXT DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_fellow_day (fellow_user_id, report_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Training Academy modules + per-Fellow completion.
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_modules (
            id INT AUTO_INCREMENT PRIMARY KEY, doc_key VARCHAR(255) NOT NULL UNIQUE,
            category VARCHAR(60) NOT NULL DEFAULT 'Training & Playbooks', title VARCHAR(240) NOT NULL,
            description VARCHAR(400) DEFAULT NULL, doc_url VARCHAR(500) DEFAULT NULL, video_url VARCHAR(500) DEFAULT NULL,
            sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_module_progress (
            id INT AUTO_INCREMENT PRIMARY KEY, fellow_user_id INT NOT NULL, module_id INT NOT NULL,
            completed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uniq_fm (fellow_user_id, module_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Certification exam: question bank + attempts.
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_quiz_questions (
            id INT AUTO_INCREMENT PRIMARY KEY, question VARCHAR(600) NOT NULL, options_json TEXT NOT NULL,
            correct_index TINYINT NOT NULL DEFAULT 0, sort_order INT NOT NULL DEFAULT 0, is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_quiz_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY, fellow_user_id INT NOT NULL, score TINYINT NOT NULL DEFAULT 0,
            passed TINYINT(1) NOT NULL DEFAULT 0, total INT NOT NULL DEFAULT 0, correct INT NOT NULL DEFAULT 0,
            taken_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_fqa (fellow_user_id, taken_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        /* One shared task workspace between admin and Fellow. Tasks used to live
           in two places at once - fellow_tasks (My Day) and role='fellow' rows in
           ecosystem_assignments (Overview) - with different powers in each and no
           way to discuss either. fellow_tasks is now the only task table, and
           every task carries a conversation. */
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_task_messages (
            id INT AUTO_INCREMENT PRIMARY KEY, task_id INT NOT NULL,
            sender_user_id INT NOT NULL, sender_role VARCHAR(20) NOT NULL,
            body TEXT NOT NULL, attachment_url VARCHAR(500) DEFAULT NULL,
            read_by_admin TINYINT(1) NOT NULL DEFAULT 0, read_by_fellow TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ftm_task (task_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Reusable briefs, so recurring work is not retyped every week.
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_task_templates (
            id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(160) NOT NULL,
            title VARCHAR(200) NOT NULL, instructions TEXT DEFAULT NULL,
            priority VARCHAR(20) NOT NULL DEFAULT 'medium', due_in_days INT DEFAULT NULL,
            work_target VARCHAR(24) DEFAULT NULL, work_filter TEXT DEFAULT NULL, target_count INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        foreach ([
            'accepted_at' => 'TIMESTAMP NULL DEFAULT NULL',
            'submitted_at' => 'TIMESTAMP NULL DEFAULT NULL',
            'deliverable_url' => 'VARCHAR(500) DEFAULT NULL',
            'last_message_at' => 'TIMESTAMP NULL DEFAULT NULL',
            'declined_reason' => 'VARCHAR(500) DEFAULT NULL',
            'migrated_from_assignment' => 'INT DEFAULT NULL',
            // Ties a task to the screen that does the work, so "verify 25 Queens
            // schools" opens the filtered list and counts itself.
            'work_target' => 'VARCHAR(24) DEFAULT NULL',
            'work_filter' => 'TEXT DEFAULT NULL',
            'target_count' => 'INT DEFAULT NULL',
            'requested_by_fellow' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'overdue_notified_on' => 'DATE DEFAULT NULL',
        ] as $col => $ddl) {
            try {
                $has = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fellow_tasks' AND COLUMN_NAME = " . db()->quote($col))->fetchColumn();
                if ((int) $has === 0) db()->exec("ALTER TABLE fellow_tasks ADD COLUMN `$col` $ddl");
            } catch (Throwable $e) { if (app_debug()) error_log("fellow_tasks $col: " . $e->getMessage()); }
        }
        fellow_tasks_absorb_assignments();
        // Demo rows a Fellow can load to learn the tool, then clear.
        try {
            $has = db()->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'fellow_orgs' AND COLUMN_NAME = 'is_demo'")->fetchColumn();
            if ((int) $has === 0) db()->exec("ALTER TABLE fellow_orgs ADD COLUMN is_demo TINYINT(1) NOT NULL DEFAULT 0");
        } catch (Throwable $e) { if (app_debug()) error_log('fellow_orgs is_demo: ' . $e->getMessage()); }
        fellow_seed_defaults();
    } catch (Throwable $e) { if (app_debug()) error_log('fellow_ops_ensure_schema: ' . $e->getMessage()); }
    $ready = true;
}

/** Statuses a task moves through, and who may set them. */
const FELLOW_TASK_STATUSES = ['not_started', 'accepted', 'in_progress', 'waiting', 'submitted', 'needs_review', 'completed', 'declined'];

/** Fold the old role='fellow' assignments into fellow_tasks so a Fellow has one
 *  task list instead of two. Idempotent: each source row is stamped on the task
 *  it became, so a re-run imports nothing. The originals are left in place
 *  (other roles still use that table) but are no longer read for Fellows. */
function fellow_tasks_absorb_assignments(): int
{
    $moved = 0;
    try {
        $rows = db()->query("SELECT a.* FROM ecosystem_assignments a
            WHERE a.role = 'fellow' AND NOT EXISTS (
                SELECT 1 FROM fellow_tasks t WHERE t.migrated_from_assignment = a.id)")->fetchAll();
        if (!$rows) return 0;
        $ins = db()->prepare('INSERT INTO fellow_tasks (fellow_user_id, assigned_by_user_id, title, instructions,
                due_date, priority, status, notes, migrated_from_assignment, created_at, accepted_at, completed_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $a) {
            $st = (string) ($a['status'] ?? 'active');
            $status = $st === 'completed' ? 'completed' : ($st === 'declined' ? 'declined' : ($st === 'accepted' ? 'accepted' : 'not_started'));
            $ins->execute([
                (int) $a['user_id'], null,
                mb_substr((string) $a['title'], 0, 200), $a['detail'] ?: null,
                $a['assign_date'] ?: null, 'medium', $status,
                $a['volunteer_note'] ?: null, (int) $a['id'], $a['created_at'],
                in_array($status, ['accepted', 'completed'], true) ? $a['responded_at'] : null,
                $status === 'completed' ? $a['responded_at'] : null,
            ]);
            $moved++;
        }
    } catch (Throwable $e) { if (app_debug()) error_log('fellow_tasks_absorb_assignments: ' . $e->getMessage()); }
    return $moved;
}

/** One task with its conversation, for whichever side is asking. Marks the
 *  other side's messages read, so unread badges mean "not yet seen by me". */
function fellow_task_thread(int $taskId, string $side): array
{
    fellow_ops_ensure_schema();
    $s = db()->prepare("SELECT t.*, u.full_name AS fellow_name, a.full_name AS assigned_by_name
        FROM fellow_tasks t LEFT JOIN users u ON u.id = t.fellow_user_id
        LEFT JOIN users a ON a.id = t.assigned_by_user_id WHERE t.id = ? LIMIT 1");
    $s->execute([$taskId]);
    $task = $s->fetch();
    if (!$task) return [];
    $col = $side === 'admin' ? 'read_by_admin' : 'read_by_fellow';
    db()->prepare("UPDATE fellow_task_messages SET $col = 1 WHERE task_id = ?")->execute([$taskId]);
    $m = db()->prepare("SELECT m.id, m.sender_role, m.body, m.attachment_url, m.created_at, u.full_name AS sender_name
        FROM fellow_task_messages m LEFT JOIN users u ON u.id = m.sender_user_id
        WHERE m.task_id = ? ORDER BY m.created_at ASC, m.id ASC");
    $m->execute([$taskId]);
    $task['is_overdue'] = !empty($task['due_date']) && (string) $task['due_date'] < date('Y-m-d')
        && !in_array((string) $task['status'], ['completed', 'declined'], true);
    $task['progress'] = fellow_task_progress($task);
    return ['task' => $task, 'messages' => $m->fetchAll()];
}

/** Post to a task's conversation and notify the other side. */
function fellow_task_post(int $taskId, int $userId, string $role, string $body, string $attachment = ''): void
{
    fellow_ops_ensure_schema();
    $body = mb_substr(trim($body), 0, 4000);
    if ($body === '') json(['error' => 'Write a message first.'], 422);
    $fromAdmin = $role !== 'fellow';
    db()->prepare('INSERT INTO fellow_task_messages (task_id, sender_user_id, sender_role, body, attachment_url, read_by_admin, read_by_fellow)
        VALUES (?,?,?,?,?,?,?)')
        ->execute([$taskId, $userId, $fromAdmin ? 'admin' : 'fellow', $body,
            mb_substr(trim($attachment), 0, 500) ?: null, $fromAdmin ? 1 : 0, $fromAdmin ? 0 : 1]);
    db()->prepare('UPDATE fellow_tasks SET last_message_at = NOW() WHERE id = ?')->execute([$taskId]);
    $t = db()->prepare('SELECT fellow_user_id, title FROM fellow_tasks WHERE id = ? LIMIT 1');
    $t->execute([$taskId]);
    $task = $t->fetch();
    if (!$task) return;
    try {
        if ($fromAdmin) {
            new_school_add_notification(null, 'fellow', 'fellow_task', 'Reply on: ' . (string) $task['title'],
                mb_substr($body, 0, 160), ['task_id' => $taskId], (int) $task['fellow_user_id']);
        } else {
            new_school_add_notification(null, 'admin', 'fellow_task', 'Fellow replied on: ' . (string) $task['title'],
                mb_substr($body, 0, 160), ['task_id' => $taskId]);
        }
    } catch (Throwable $e) { /* best effort */ }
}

/* ==================== Donations ====================
 * Online giving for anyone — a visitor, or a partner/sponsor/media/volunteer
 * signed into their portal. Runs on the store's existing, already-verified
 * Stripe and PayPal plumbing rather than a second integration, and issues a
 * receipt to the donor with a copy to the admins.
 *
 * This is a 501(c)(3), so a donation receipt is a tax document, not a thank-you
 * note. The organisation's legal name, EIN and address are ADMIN-ENTERED and
 * never invented here: with the EIN missing the receipt says so plainly rather
 * than printing something that looks official and is not.
 */

const DONATION_STATUSES = ['pending', 'paid', 'failed', 'refunded'];

/** Organisation identity used on receipts, editable by an admin. */
function org_identity(): array
{
    $keys = ['org_legal_name', 'org_ein', 'org_address', 'org_email', 'org_receipt_signer'];
    $out = array_fill_keys($keys, '');
    try {
        $in = implode(',', array_fill(0, count($keys), '?'));
        $s = db()->prepare("SELECT meta_key, meta_value FROM app_meta WHERE meta_key IN ($in)");
        $s->execute($keys);
        foreach ($s->fetchAll() as $r) $out[(string) $r['meta_key']] = (string) $r['meta_value'];
    } catch (Throwable $e) { if (app_debug()) error_log('org_identity: ' . $e->getMessage()); }
    // The payee name is already fixed across the mail templates; the rest must
    // be filled in by an admin before receipts are legally complete.
    if ($out['org_legal_name'] === '') $out['org_legal_name'] = 'TrendCatch Gives Back Inc.';
    return $out;
}

function org_identity_save(array $b): void
{
    $map = [
        'org_legal_name' => 200, 'org_ein' => 40, 'org_address' => 400,
        'org_email' => 160, 'org_receipt_signer' => 160,
    ];
    $s = db()->prepare("INSERT INTO app_meta (meta_key, meta_value) VALUES (?, ?)
        ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = NOW()");
    foreach ($map as $k => $len) {
        if (!array_key_exists($k, $b)) continue;
        $s->execute([$k, mb_substr(trim((string) $b[$k]), 0, $len)]);
    }
}

function donations_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS donations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            donation_no VARCHAR(24) NOT NULL UNIQUE,
            receipt_no VARCHAR(24) DEFAULT NULL UNIQUE,
            user_id INT DEFAULT NULL,
            donor_name VARCHAR(160) NOT NULL,
            email VARCHAR(160) NOT NULL,
            organization VARCHAR(200) DEFAULT NULL,
            donor_role VARCHAR(30) DEFAULT NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            currency VARCHAR(8) NOT NULL DEFAULT 'usd',
            designation VARCHAR(80) DEFAULT NULL,
            message VARCHAR(1000) DEFAULT NULL,
            is_anonymous TINYINT(1) NOT NULL DEFAULT 0,
            provider VARCHAR(30) DEFAULT NULL,
            payment_status ENUM('pending','paid','failed','refunded') NOT NULL DEFAULT 'pending',
            payment_session_id VARCHAR(160) DEFAULT NULL,
            payment_intent_id VARCHAR(160) DEFAULT NULL,
            payment_error TEXT DEFAULT NULL,
            paid_at TIMESTAMP NULL DEFAULT NULL,
            receipt_url VARCHAR(300) DEFAULT NULL,
            receipt_sent_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_don_status (payment_status, created_at), INDEX idx_don_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { if (app_debug()) error_log('donations_ensure_schema: ' . $e->getMessage()); }
    $ready = true;
}

/** What a donation may be earmarked for. Kept deliberately short and true to
 *  what the program actually funds. */
function donation_designations(): array
{
    return ['Where it is needed most', 'Student scholarships', 'School impact grant', 'Educator recognition', 'Showcase night'];
}

/** Build a receipt PDF. Returns [filename, bytes]. */
function donation_receipt_pdf(array $d): array
{
    require_once __DIR__ . '/simple_pdf.php';
    $org = org_identity();
    $pdf = new SimplePdf();
    $pdf->title($org['org_legal_name']);
    if ($org['org_address'] !== '') $pdf->line($org['org_address']);
    if ($org['org_email'] !== '') $pdf->line($org['org_email']);
    $pdf->spacer(6);
    $pdf->heading('Official donation receipt');
    $pdf->line('Receipt number: ' . (string) ($d['receipt_no'] ?? $d['donation_no']), true);
    $pdf->line('Date received: ' . date('F j, Y', strtotime((string) ($d['paid_at'] ?: $d['created_at']))));
    $pdf->spacer(4);

    $pdf->heading('Donor');
    $pdf->line((string) $d['donor_name'], true);
    if (!empty($d['organization'])) $pdf->line((string) $d['organization']);
    $pdf->line((string) $d['email']);
    $pdf->spacer(4);

    $pdf->heading('Contribution');
    $pdf->line('Amount: ' . strtoupper((string) $d['currency']) . ' ' . number_format((float) $d['amount'], 2), true);
    if (!empty($d['designation'])) $pdf->line('Designated for: ' . (string) $d['designation']);
    $pdf->line('Paid by: ' . ucfirst((string) ($d['provider'] ?: 'card')));
    $pdf->spacer(6);

    $pdf->heading('For your tax records');
    /* The two statements the IRS expects on a written acknowledgement: the
       organisation's tax status with its EIN, and whether anything was given in
       return. If the EIN has not been entered, say so rather than imply one. */
    if (trim($org['org_ein']) !== '') {
        $pdf->line($org['org_legal_name'] . ' is a tax-exempt organization under section 501(c)(3) of the Internal Revenue Code.');
        $pdf->line('EIN: ' . $org['org_ein'], true);
    } else {
        $pdf->line('This receipt is not yet complete for tax purposes: the organization has not recorded its EIN.');
        $pdf->line('Please contact us for a completed receipt before filing.');
    }
    $pdf->line('No goods or services were provided in exchange for this contribution.');
    $pdf->line('Please keep this receipt with your tax records.');
    $pdf->spacer(6);
    if ($org['org_receipt_signer'] !== '') {
        $pdf->line('With thanks,');
        $pdf->line($org['org_receipt_signer'], true);
    }
    $name = 'receipt-' . preg_replace('/[^A-Za-z0-9\-]/', '', (string) ($d['receipt_no'] ?? $d['donation_no'])) . '.pdf';
    return [$name, $pdf->output()];
}

/** Issue the receipt: store the PDF, email the donor, copy the admins. */
function donation_issue_receipt(int $id): bool
{
    donations_ensure_schema();
    $s = db()->prepare('SELECT * FROM donations WHERE id = ? LIMIT 1');
    $s->execute([$id]);
    $d = $s->fetch();
    if (!$d || (string) $d['payment_status'] !== 'paid') return false;

    if (empty($d['receipt_no'])) {
        // Sequential within the year, so receipts read like records not hashes.
        $seq = (int) db()->query("SELECT COUNT(*) FROM donations WHERE receipt_no IS NOT NULL AND YEAR(created_at) = YEAR(CURDATE())")->fetchColumn() + 1;
        $d['receipt_no'] = 'R' . date('Y') . '-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
        db()->prepare('UPDATE donations SET receipt_no = ? WHERE id = ?')->execute([$d['receipt_no'], $id]);
    }

    [$fileName, $bytes] = donation_receipt_pdf($d);
    $dir = __DIR__ . '/uploads/receipts';
    $url = null;
    if ((is_dir($dir) || mkdir($dir, 0775, true) || is_dir($dir)) && file_put_contents($dir . '/' . $fileName, $bytes) !== false) {
        $url = '/api/uploads/receipts/' . $fileName;
        db()->prepare('UPDATE donations SET receipt_url = ? WHERE id = ?')->execute([$url, $id]);
    }

    $org = org_identity();
    $amount = strtoupper((string) $d['currency']) . ' ' . number_format((float) $d['amount'], 2);
    $body = "Dear " . explode(' ', (string) $d['donor_name'])[0] . ",\n\n"
        . "Thank you for your gift of $amount to " . $org['org_legal_name'] . ".\n\n"
        . "Your official receipt is attached, numbered " . (string) $d['receipt_no'] . ". Please keep it with your tax records.\n\n"
        . ($d['designation'] ? "You asked that it go towards: " . (string) $d['designation'] . ".\n\n" : '')
        . "Every dollar funds the Student Impact Challenge itself - the scholarships, the school-impact grant and the showcase night - "
        . "rather than any one student.\n\nWith thanks,\n" . ($org['org_receipt_signer'] ?: $org['org_legal_name']) . "\nFrantzCoutard.com";
    // mail_queue_enqueue expects filename/data/mime.
    $attach = [['filename' => $fileName, 'data' => $bytes, 'mime' => 'application/pdf']];
    $sent = false;
    if (function_exists('mail_queue_enqueue')) {
        $sent = (bool) mail_queue_enqueue('donation_receipt', (string) $d['email'], 'Your donation receipt ' . (string) $d['receipt_no'], $body, null, $attach);
    }
    // The admins get their own copy so finance never depends on the donor forwarding it.
    $adminTo = trim($org['org_email']) !== '' ? $org['org_email'] : (string) env('ADMIN_EMAIL', '');
    if ($adminTo !== '' && function_exists('mail_queue_enqueue')) {
        mail_queue_enqueue('donation_receipt_copy', $adminTo,
            'Donation received: ' . $amount . ' from ' . (string) $d['donor_name'],
            "A donation was received and the receipt sent to the donor.\n\n"
            . "Receipt: " . (string) $d['receipt_no'] . "\nDonor: " . (string) $d['donor_name'] . " <" . (string) $d['email'] . ">\n"
            . ($d['organization'] ? "Organization: " . (string) $d['organization'] . "\n" : '')
            . "Amount: $amount\nDesignation: " . ((string) $d['designation'] ?: 'Where it is needed most') . "\n"
            . "Paid by: " . ucfirst((string) $d['provider']) . "\n", null, $attach);
    }
    try {
        new_school_add_notification(null, 'admin', 'donation', 'Donation received: ' . $amount,
            (string) $d['donor_name'] . ($d['organization'] ? ' (' . (string) $d['organization'] . ')' : ''), ['donation_id' => $id]);
    } catch (Throwable $e) { /* best effort */ }

    if ($sent) db()->prepare('UPDATE donations SET receipt_sent_at = NOW() WHERE id = ?')->execute([$id]);
    return $sent;
}

/** Mark a donation paid once, verifying the provider's amount against ours. */
function donation_mark_paid(string $donationNo, string $provider, string $intentId, string $sessionId = '', ?array $verify = null): array
{
    donations_ensure_schema();
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lk = $pdo->prepare('SELECT id, payment_status, payment_session_id, amount, currency FROM donations WHERE donation_no = ? LIMIT 1 FOR UPDATE');
        $lk->execute([$donationNo]);
        $row = $lk->fetch();
        if (!$row) { $pdo->rollBack(); json(['error' => 'Donation not found.'], 404); }
        if ((string) $row['payment_status'] === 'paid') { $pdo->commit(); return ['id' => (int) $row['id'], 'already' => true]; }

        if ($verify !== null) {
            // The provider's session must be the one we opened for THIS donation.
            $expect = (string) ($verify['expect_session'] ?? '');
            $stored = (string) ($row['payment_session_id'] ?? '');
            if ($expect === '' || $stored === '' || !hash_equals($stored, $expect)) {
                $pdo->rollBack();
                json(['error' => 'Payment does not match this donation.'], 400);
            }
            if (array_key_exists('amount_minor', $verify) && $verify['amount_minor'] !== null) {
                $ourMinor = (int) round(((float) $row['amount']) * 100);
                if ((int) $verify['amount_minor'] !== $ourMinor) {
                    $pdo->rollBack();
                    json(['error' => 'Paid amount does not match the donation.'], 400);
                }
                $cur = strtoupper((string) ($verify['currency'] ?? ''));
                if ($cur !== '' && $cur !== strtoupper((string) $row['currency'])) {
                    $pdo->rollBack();
                    json(['error' => 'Payment currency does not match the donation.'], 400);
                }
            }
        }
        $pdo->prepare("UPDATE donations SET payment_status = 'paid', provider = ?, payment_intent_id = ?, paid_at = NOW() WHERE id = ?")
            ->execute([$provider, $intentId, (int) $row['id']]);
        $pdo->commit();
        return ['id' => (int) $row['id'], 'already' => false];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* ==================== Fellow: student verification via the school ====================
 * A Fellow chases student registrations by calling the SCHOOL — adult staff on
 * new_school_schools. They see a student's name, participant id, grade and
 * approval statuses, and never a minor's phone, email, address, date of birth,
 * age or parent contact: the roster is filtered through NS_STUDENT_SAFE_KEYS,
 * the same whitelist the teacher view already uses, rather than a second rule
 * that could drift away from it.
 */

const FELLOW_SCHOOL_CALL_OUTCOMES = ['reached', 'left_message', 'no_answer', 'wrong_number', 'call_back', 'not_interested'];

/** Log of Fellow calls to a school about its students. */
function fellow_school_calls_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS fellow_school_calls (
            id INT AUTO_INCREMENT PRIMARY KEY, school_id INT NOT NULL, fellow_user_id INT NOT NULL,
            spoke_to VARCHAR(160) DEFAULT NULL, outcome VARCHAR(24) NOT NULL DEFAULT 'reached',
            note VARCHAR(1000) DEFAULT NULL, follow_up_date DATE DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_fsc_school (school_id, created_at), INDEX idx_fsc_fellow (fellow_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { if (app_debug()) error_log('fellow_school_calls_ensure_schema: ' . $e->getMessage()); }
    $ready = true;
}

/** Schools to work through, with how many of their students are still waiting on
 *  an approval, the adult staff to ring, and when this team last called them. */
function fellow_school_queue(array $q): array
{
    fellow_school_calls_ensure_schema();
    $pending = "(SELECT COUNT(*) FROM new_school_students s WHERE s.school_id = sc.id
        AND (s.teacher_approval_status = 'pending' OR s.parent_consent_status = 'pending'))";
    $students = "(SELECT COUNT(*) FROM new_school_students s WHERE s.school_id = sc.id)";
    $lastCall = "(SELECT MAX(c.created_at) FROM fellow_school_calls c WHERE c.school_id = sc.id)";
    $where = ['1=1'];
    $args = [];
    if (!empty($q['pending_only'])) $where[] = "$pending > 0";
    if (!empty($q['never_called'])) $where[] = "$lastCall IS NULL";
    if (!empty($q['has_students'])) $where[] = "$students > 0";
    if (trim((string) ($q['district'] ?? '')) !== '') { $where[] = 'sc.school_district = ?'; $args[] = trim((string) $q['district']); }
    if (($s = trim((string) ($q['q'] ?? ''))) !== '') {
        $where[] = '(sc.school_name LIKE ? OR sc.school_district LIKE ? OR sc.principal_name LIKE ?)';
        $like = '%' . $s . '%'; array_push($args, $like, $like, $like);
    }
    $w = implode(' AND ', $where);
    $cnt = db()->prepare("SELECT COUNT(*) FROM new_school_schools sc WHERE $w");
    $cnt->execute($args);
    $total = (int) $cnt->fetchColumn();
    ['per' => $per, 'page' => $page, 'offset' => $off] = page_window($q, 25);
    // Only institutional columns here — staff are adults, students are counted not listed.
    $rows = db()->prepare("SELECT sc.id, sc.school_name, sc.school_district, sc.main_phone,
            sc.principal_name, sc.administrator_name, sc.administrator_email, sc.administrator_phone,
            sc.status, sc.claim_status, $students AS student_count, $pending AS pending_count, $lastCall AS last_call
        FROM new_school_schools sc WHERE $w
        ORDER BY pending_count DESC, last_call IS NOT NULL, last_call ASC, sc.school_name ASC
        LIMIT $per OFFSET $off");
    $rows->execute($args);
    return ['schools' => $rows->fetchAll(), 'total' => $total, 'page' => $page, 'per' => $per,
        'outcomes' => FELLOW_SCHOOL_CALL_OUTCOMES];
}

/** One school's roster for a Fellow: statuses only, never a minor's contact
 *  details. Runs every row through the existing teacher-safe whitelist. */
function fellow_school_students(int $schoolId): array
{
    fellow_school_calls_ensure_schema();
    $sc = db()->prepare('SELECT id, school_name, school_district, main_phone, principal_name,
            administrator_name, administrator_email, administrator_phone, status, claim_status
        FROM new_school_schools WHERE id = ? LIMIT 1');
    $sc->execute([$schoolId]);
    $school = $sc->fetch();
    if (!$school) return [];
    $st = db()->prepare("SELECT id, full_name, participant_id, grade_level, school_id, teacher_id, school_name,
            parent_consent_status, school_approval_status, teacher_approval_status, submission_status, overall_status,
            created_at, updated_at
        FROM new_school_students WHERE school_id = ? ORDER BY full_name LIMIT 500");
    $st->execute([$schoolId]);
    // Belt and braces: the SELECT is already narrow, and the whitelist enforces it.
    $students = new_school_redact_rows($st->fetchAll(), NS_STUDENT_SAFE_KEYS);
    $calls = db()->prepare("SELECT c.id, c.spoke_to, c.outcome, c.note, c.follow_up_date, c.created_at, u.full_name AS fellow_name
        FROM fellow_school_calls c LEFT JOIN users u ON u.id = c.fellow_user_id
        WHERE c.school_id = ? ORDER BY c.created_at DESC LIMIT 30");
    $calls->execute([$schoolId]);
    return ['school' => $school, 'students' => $students, 'calls' => $calls->fetchAll(),
        'outcomes' => FELLOW_SCHOOL_CALL_OUTCOMES];
}

/** Clamp the page/per-page pair once, everywhere. A caller can ask for a big
 *  page but never an unbounded one — the whole point of paging these lists. */
function page_window(array $q, int $default = 50, int $max = 200): array
{
    $per = (int) ($q['per'] ?? $default);
    $per = max(10, min($max, $per > 0 ? $per : $default));
    $page = max(1, (int) ($q['page'] ?? 1));
    return ['per' => $per, 'page' => $page, 'offset' => ($page - 1) * $per];
}

/** The Fellow's prospects, filtered and paged on the server. This used to hand
 *  the browser every row so it could filter there, which falls over as soon as
 *  a Fellow bulk-imports a real list. */
function fellow_orgs_query(int $fellowId, array $q): array
{
    fellow_ops_ensure_schema();
    $where = ['fellow_user_id = ?'];
    $args = [$fellowId];
    foreach (['stage' => 'stage', 'priority' => 'priority', 'category' => 'category'] as $k => $col) {
        if (trim((string) ($q[$k] ?? '')) !== '') { $where[] = "$col = ?"; $args[] = trim((string) $q[$k]); }
    }
    // "Open" hides the dead ends; that is the list a Fellow actually works.
    if (($q['view'] ?? '') === 'open') $where[] = "stage NOT IN ('not_interested','no_response','closed_lost')";
    elseif (($q['view'] ?? '') === 'won') $where[] = "stage IN ('confirmed','paid')";
    $s = trim((string) ($q['q'] ?? ''));
    if ($s !== '') {
        $where[] = '(name LIKE ? OR category LIKE ? OR industry LIKE ? OR location LIKE ?)';
        $like = '%' . $s . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $w = implode(' AND ', $where);
    $cnt = db()->prepare("SELECT COUNT(*) FROM fellow_orgs WHERE $w");
    $cnt->execute($args);
    $total = (int) $cnt->fetchColumn();
    ['per' => $per, 'page' => $page, 'offset' => $offset] = page_window($q);
    // Only the columns the list renders — fit_notes/internal_notes are big and unused here.
    $rows = db()->prepare("SELECT id, name, website, industry, category, location, priority, stage, est_value, is_demo, updated_at
        FROM fellow_orgs WHERE $w ORDER BY updated_at DESC LIMIT $per OFFSET $offset");
    $rows->execute($args);
    return ['orgs' => $rows->fetchAll(), 'total' => $total, 'page' => $page, 'per' => $per];
}

/** Headline numbers for the CRM, computed in SQL so they no longer depend on the
 *  browser holding every row. */
function fellow_orgs_totals(int $fellowId): array
{
    fellow_ops_ensure_schema();
    $s = db()->prepare("SELECT COUNT(*) AS orgs,
            COALESCE(SUM(CASE WHEN stage NOT IN ('closed_lost','not_interested','no_response') THEN est_value ELSE 0 END),0) AS pipeline,
            SUM(stage IN ('confirmed','paid')) AS won,
            SUM(is_demo = 1) AS demo
        FROM fellow_orgs WHERE fellow_user_id = ?");
    $s->execute([$fellowId]);
    $r = $s->fetch() ?: [];
    return ['orgs' => (int) ($r['orgs'] ?? 0), 'pipeline' => (int) ($r['pipeline'] ?? 0),
        'won' => (int) ($r['won'] ?? 0), 'demo' => (int) ($r['demo'] ?? 0)];
}

/** The call list, paged. Was silently capped at 100 with no way to see past it. */
function fellow_call_list(int $fellowId, array $q): array
{
    fellow_ops_ensure_schema();
    /* Keep the original rule: any contact holding a phone qualifies the org, with
       the primary one preferred for display. Narrowing this to is_primary would
       silently drop orgs whose phone contact was never marked primary. */
    $contact = "(SELECT c.name FROM fellow_contacts c WHERE c.org_id = o.id AND c.phone <> '' ORDER BY c.is_primary DESC, c.id LIMIT 1)";
    $phone = "(SELECT c.phone FROM fellow_contacts c WHERE c.org_id = o.id AND c.phone <> '' ORDER BY c.is_primary DESC, c.id LIMIT 1)";
    $lastCall = "(SELECT MAX(a.created_at) FROM fellow_activities a WHERE a.org_id = o.id AND a.type = 'call')";
    $where = ['o.fellow_user_id = ?', "EXISTS (SELECT 1 FROM fellow_contacts c WHERE c.org_id = o.id AND c.phone <> '')"];
    $args = [$fellowId];
    if (trim((string) ($q['stage'] ?? '')) !== '') { $where[] = 'o.stage = ?'; $args[] = trim((string) $q['stage']); }
    if (!empty($q['never_called'])) $where[] = "$lastCall IS NULL";
    $s = trim((string) ($q['q'] ?? ''));
    if ($s !== '') { $where[] = "(o.name LIKE ? OR $contact LIKE ? OR $phone LIKE ?)"; $like = '%' . $s . '%'; array_push($args, $like, $like, $like); }
    $w = implode(' AND ', $where);
    $cnt = db()->prepare("SELECT COUNT(*) FROM fellow_orgs o WHERE $w");
    $cnt->execute($args);
    $total = (int) $cnt->fetchColumn();
    ['per' => $per, 'page' => $page, 'offset' => $offset] = page_window($q);
    // Never-called first, then longest since the last call — the order to dial in.
    $rows = db()->prepare("SELECT o.id, o.name, o.stage, o.priority,
            $contact AS contact_name, $phone AS phone, $lastCall AS last_call
        FROM fellow_orgs o WHERE $w ORDER BY (last_call IS NULL) DESC, last_call ASC, o.name ASC LIMIT $per OFFSET $offset");
    $rows->execute($args);
    return ['calls' => $rows->fetchAll(), 'total' => $total, 'page' => $page, 'per' => $per];
}

/** Store a file handed in on a task. Wider than media uploads (a Fellow's
 *  deliverable is usually a sheet or a doc, not a picture) but still an
 *  allow-list, checked against the real MIME rather than the filename. */
function fellow_task_store_upload(string $field = 'file'): array
{
    if (empty($_FILES[$field]) || ($_FILES[$field]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        json(['error' => 'No file uploaded.'], 422);
    }
    $f = $_FILES[$field];
    if ($f['size'] > 12 * 1024 * 1024) json(['error' => 'File must be 12MB or smaller.'], 422);
    $allowed = [
        'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'text/plain' => 'txt', 'text/csv' => 'csv', 'application/csv' => 'csv',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-powerpoint' => 'ppt',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
    ];
    $mime = function_exists('mime_content_type') ? (string) mime_content_type($f['tmp_name']) : (string) ($f['type'] ?? '');
    // Office files and CSVs are often reported as generic; fall back to the
    // extension, but only for extensions already on the allow-list.
    $ext = strtolower((string) pathinfo((string) $f['name'], PATHINFO_EXTENSION));
    $safe = $allowed[$mime] ?? (in_array($ext, $allowed, true) ? $ext : null);
    if ($safe === null) json(['error' => 'Allowed files: PDF, Word, Excel, PowerPoint, CSV, TXT or an image.'], 422);
    $dir = __DIR__ . '/uploads/tasks';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) json(['error' => 'Could not create upload directory.'], 500);
    $name = 'task-' . bin2hex(random_bytes(8)) . '.' . $safe;
    if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) json(['error' => 'Failed to save the uploaded file.'], 500);
    return ['url' => '/api/uploads/tasks/' . $name, 'name' => mb_substr((string) $f['name'], 0, 160)];
}

/** Live progress for a task tied to a work screen, so nobody counts by hand.
 *  Today only school verification is wired; unknown targets return null. */
function fellow_task_progress(array $task): ?array
{
    if ((string) ($task['work_target'] ?? '') !== 'schools') return null;
    $target = (int) ($task['target_count'] ?? 0);
    $filter = [];
    if (!empty($task['work_filter'])) {
        $d = json_decode((string) $task['work_filter'], true);
        if (is_array($d)) $filter = $d;
    }
    $where = ["category = 'school_contact'", 'fellow_user_id = ?'];
    $args = [(int) $task['fellow_user_id']];
    foreach (['region', 'priority', 'school_type'] as $col) {
        if (trim((string) ($filter[$col] ?? '')) !== '') { $where[] = "$col = ?"; $args[] = trim((string) $filter[$col]); }
    }
    $w = implode(' AND ', $where);
    $tot = db()->prepare("SELECT COUNT(*) FROM research_entries WHERE $w");
    $tot->execute($args);
    $ver = db()->prepare("SELECT COUNT(*) FROM research_entries WHERE $w AND status = 'verified'");
    $ver->execute($args);
    $inScope = (int) $tot->fetchColumn();
    $done = (int) $ver->fetchColumn();
    $goal = $target > 0 ? $target : $inScope;
    return ['done' => $done, 'goal' => $goal, 'in_scope' => $inScope,
        'pct' => $goal > 0 ? min(100, (int) round(($done / $goal) * 100)) : 0, 'filter' => $filter];
}

/** Email each Fellow once a day about tasks that have gone past their due date,
 *  and tell the admins who is behind. Driven by api/task_reminders.php (cron);
 *  `overdue_notified_on` keeps it to one nudge per task per day. */
function fellow_task_overdue_digest(): array
{
    fellow_ops_ensure_schema();
    $rows = db()->query("SELECT t.id, t.title, t.due_date, t.fellow_user_id, u.full_name, u.email
        FROM fellow_tasks t JOIN users u ON u.id = t.fellow_user_id
        WHERE t.due_date IS NOT NULL AND t.due_date < CURDATE()
          AND t.status NOT IN ('completed','declined')
          AND (t.overdue_notified_on IS NULL OR t.overdue_notified_on < CURDATE())
        ORDER BY u.full_name, t.due_date")->fetchAll();
    if (!$rows) return ['fellows' => 0, 'tasks' => 0];
    $byFellow = [];
    foreach ($rows as $r) $byFellow[(int) $r['fellow_user_id']][] = $r;
    $sent = 0;
    foreach ($byFellow as $list) {
        $to = trim((string) ($list[0]['email'] ?? ''));
        $name = (string) ($list[0]['full_name'] ?? 'there');
        $lines = '';
        foreach ($list as $r) $lines .= '- ' . $r['title'] . ' (was due ' . $r['due_date'] . ")\n";
        $n = count($list);
        $body = "Hi " . explode(' ', $name)[0] . ",\n\n"
            . "You have $n task" . ($n === 1 ? '' : 's') . " past the due date:\n\n" . $lines
            . "\nIf something is blocking you, open the task and tell your manager there - that is what the conversation is for. "
            . "If a date is simply no longer realistic, say so and it can be moved.\n\nFrantzCoutard.com";
        if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL)) {
            if (function_exists('mail_queue_enqueue')) mail_queue_enqueue('task_overdue', $to, "$n overdue task" . ($n === 1 ? '' : 's'), $body);
            $sent++;
        }
        try {
            new_school_add_notification(null, 'fellow', 'fellow_task', 'Overdue: ' . $n . ' task' . ($n === 1 ? '' : 's'),
                'Open My Tasks and either move them on or say what is blocking you.', [], (int) $list[0]['fellow_user_id']);
        } catch (Throwable $e) { /* best effort */ }
        foreach ($list as $r) {
            db()->prepare('UPDATE fellow_tasks SET overdue_notified_on = CURDATE() WHERE id = ?')->execute([(int) $r['id']]);
        }
    }
    try {
        new_school_add_notification(null, 'admin', 'fellow_task', count($rows) . ' overdue Fellow task' . (count($rows) === 1 ? '' : 's'),
            'Across ' . count($byFellow) . ' Fellow' . (count($byFellow) === 1 ? '' : 's') . '. See Fellow Command Center -> Tasks.', []);
    } catch (Throwable $e) { /* best effort */ }
    return ['fellows' => $sent, 'tasks' => count($rows)];
}

/** A Fellow's task list with unread counts, newest activity first. */
function fellow_tasks_for(int $fellowId, string $filter = 'open'): array
{
    fellow_ops_ensure_schema();
    $where = 'fellow_user_id = ?';
    if ($filter === 'open') $where .= " AND status NOT IN ('completed','declined')";
    elseif ($filter === 'done') $where .= " AND status IN ('completed','declined')";
    $s = db()->prepare("SELECT t.*, a.full_name AS assigned_by_name,
            (t.due_date IS NOT NULL AND t.due_date < CURDATE() AND t.status NOT IN ('completed','declined')) AS is_overdue,
            (SELECT COUNT(*) FROM fellow_task_messages m WHERE m.task_id = t.id) AS msgs,
            (SELECT COUNT(*) FROM fellow_task_messages m WHERE m.task_id = t.id AND m.read_by_fellow = 0) AS unread
        FROM fellow_tasks t LEFT JOIN users a ON a.id = t.assigned_by_user_id
        WHERE $where
        ORDER BY is_overdue DESC, (status = 'not_started') DESC, (due_date IS NULL), due_date ASC, t.id DESC LIMIT 200");
    $s->execute([$fellowId]);
    $rows = $s->fetchAll();
    foreach ($rows as &$r) $r['progress'] = fellow_task_progress($r);
    return $rows;
}

/** Ship the CRM with real content so no Fellow ever opens an empty screen.
 *  Each set is seeded exactly once, recorded in app_meta: an admin who deletes
 *  every starter template or question keeps it deleted rather than having the
 *  defaults silently reinstated on the next request. */
function fellow_seed_defaults(): void
{
    try {
        $done = static function (string $k): bool {
            $s = db()->prepare("SELECT meta_value FROM app_meta WHERE meta_key = ? LIMIT 1");
            $s->execute([$k]);
            return (string) $s->fetchColumn() !== '';
        };
        $mark = static function (string $k): void {
            db()->prepare("INSERT INTO app_meta (meta_key, meta_value) VALUES (?, '1') ON DUPLICATE KEY UPDATE meta_value = '1'")->execute([$k]);
        };
        if (!$done('fellow_templates_seeded') && (int) db()->query('SELECT COUNT(*) FROM fellow_templates')->fetchColumn() === 0) {
            $t = db()->prepare('INSERT INTO fellow_templates (kind, category, name, subject, body, sort_order) VALUES (?,?,?,?,?,?)');
            foreach (FELLOW_DEFAULT_TEMPLATES as $i => $row) {
                $t->execute([$row[0], $row[1], $row[2], $row[3], $row[4], ($i + 1) * 10]);
            }
            $mark('fellow_templates_seeded');
        }
        if (!$done('fellow_quiz_seeded') && (int) db()->query('SELECT COUNT(*) FROM fellow_quiz_questions')->fetchColumn() === 0) {
            $q = db()->prepare('INSERT INTO fellow_quiz_questions (question, options_json, correct_index, sort_order) VALUES (?,?,?,?)');
            foreach (FELLOW_DEFAULT_QUIZ as $i => $row) {
                $q->execute([$row[0], json_encode($row[1], JSON_UNESCAPED_UNICODE), $row[2], ($i + 1) * 10]);
            }
            $mark('fellow_quiz_seeded');
        }
    } catch (Throwable $e) { if (app_debug()) error_log('fellow_seed_defaults: ' . $e->getMessage()); }
}

/** Sample prospects a Fellow can load to see the Pipeline, Call List and
 *  Performance screens working with data. Cleared with fellow_demo_clear(). */
function fellow_demo_seed(int $fellowId): int
{
    fellow_ops_ensure_schema();
    $rows = [
        ['Riverside Community Bank', 'Financial Services', 'Corporate Sponsor', 'Brooklyn, NY', 'high', 'proposal_sent', 10000, 'Anita Rios', 'Community Relations Manager', '(718) 555-0142', 'They fund youth financial-literacy programs every year.'],
        ['Delgado Family Hardware', 'Retail', 'Local Business', 'Queens, NY', 'medium', 'first_contact', 1000, 'Tony Delgado', 'Owner', '(718) 555-0198', 'Owner hires local students every summer.'],
        ['Northside Medical Group', 'Healthcare', 'Corporate Sponsor', 'Bronx, NY', 'high', 'meeting_scheduled', 5000, 'Dr. Lena Park', 'Director of Outreach', '(718) 555-0176', 'Sponsors school health fairs — strong fit for student projects.'],
        ['Beacon Logistics', 'Transportation', 'Corporate Sponsor', 'Newark, NJ', 'medium', 'follow_up', 5000, 'Marcus Webb', 'HR Lead', '(973) 555-0121', 'Looking for an apprenticeship pipeline.'],
        ['Sunrise Grocers', 'Food & Beverage', 'Local Business', 'Staten Island, NY', 'medium', 'qualified', 1000, '', '', '', 'Six neighbourhood stores; owner is a school alum.'],
        ['Harborview Realty', 'Real Estate', 'Corporate Sponsor', 'Jersey City, NJ', 'low', 'researching', 2500, '', '', '', 'Newly opened community-giving fund — needs research.'],
        ['Kingsley Law Partners', 'Legal', 'Corporate Sponsor', 'Manhattan, NY', 'high', 'confirmed', 10000, 'Grace Kingsley', 'Managing Partner', '(212) 555-0155', 'Signed as a Gold sponsor for this season.'],
    ];
    $made = 0;
    $ins = db()->prepare('INSERT INTO fellow_orgs (fellow_user_id, created_by_user_id, name, industry, category, location, priority, stage, est_value, fit_notes, name_key, is_demo) VALUES (?,?,?,?,?,?,?,?,?,?,?,1)');
    $insC = db()->prepare('INSERT INTO fellow_contacts (org_id, name, title, phone, is_primary) VALUES (?,?,?,?,1)');
    $insA = db()->prepare('INSERT INTO fellow_activities (fellow_user_id, org_id, type, detail, created_at) VALUES (?,?,?,?, DATE_SUB(NOW(), INTERVAL ? DAY))');
    $insF = db()->prepare('INSERT INTO fellow_followups (org_id, fellow_user_id, due_date, method, reason) VALUES (?,?,?,?,?)');
    foreach ($rows as $i => $r) {
        [$name, $industry, $cat, $loc, $prio, $stage, $val, $cName, $cTitle, $cPhone, $fit] = $r;
        $key = fellow_name_key($name);
        // Scoped to this Fellow: sample data is per-person, so one Fellow loading
        // it must not block every other Fellow from ever loading their own.
        $dup = db()->prepare('SELECT id FROM fellow_orgs WHERE name_key = ? AND fellow_user_id = ? LIMIT 1');
        $dup->execute([$key, $fellowId]);
        if ($dup->fetch()) continue;
        $ins->execute([$fellowId, $fellowId, $name, $industry, $cat, $loc, $prio, $stage, $val, $fit, $key]);
        $orgId = (int) db()->lastInsertId();
        $made++;
        if ($cName !== '') $insC->execute([$orgId, $cName, $cTitle, $cPhone]);
        // A believable little history so the timeline and Performance are not blank.
        $insA->execute([$fellowId, $orgId, 'research', 'Researched the company and confirmed the fit.', $i + 6]);
        if ($stage !== 'researching' && $stage !== 'qualified') {
            $insA->execute([$fellowId, $orgId, 'email', 'Sent the first-contact email.', $i + 4]);
            $insA->execute([$fellowId, $orgId, 'call', 'Called the main line — spoke with the contact.', $i + 2]);
        }
        if ($stage === 'follow_up' || $stage === 'first_contact') {
            $insF->execute([$orgId, $fellowId, date('Y-m-d'), 'email', 'No reply yet — send a polite nudge.']);
        }
        if ($stage === 'proposal_sent') $insA->execute([$fellowId, $orgId, 'proposal', 'Sent the sponsorship proposal.', 1]);
        if ($stage === 'meeting_scheduled') $insA->execute([$fellowId, $orgId, 'meeting', 'Booked a Zoom meeting with the contact.', 1]);
    }
    return $made;
}

/** Remove every demo row this Fellow loaded (and only those). */
function fellow_demo_clear(int $fellowId): int
{
    fellow_ops_ensure_schema();
    $s = db()->prepare('SELECT id FROM fellow_orgs WHERE is_demo = 1 AND fellow_user_id = ?');
    $s->execute([$fellowId]);
    $ids = array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN) ?: []);
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    foreach (['fellow_contacts' => 'org_id', 'fellow_activities' => 'org_id', 'fellow_followups' => 'org_id', 'fellow_proposals' => 'org_id', 'fellow_meetings' => 'org_id'] as $tbl => $col) {
        try { db()->prepare("DELETE FROM $tbl WHERE $col IN ($in)")->execute($ids); } catch (Throwable $e) { /* table may lag */ }
    }
    db()->prepare("DELETE FROM fellow_orgs WHERE id IN ($in)")->execute($ids);
    return count($ids);
}

/** Scan the Academy folder and register any new document as a training module.
 *  Titles/order/category are derived from the filename so admin needn't hand-type. */
function fellow_modules_sync(): int
{
    fellow_ops_ensure_schema();
    $dirs = [dirname(__DIR__) . '/frontend/public/academy', dirname(__DIR__) . '/frontend/dist/academy'];
    $dir = '';
    foreach ($dirs as $d) { if (is_dir($d)) { $dir = $d; break; } }
    if ($dir === '') return 0;
    $files = glob($dir . '/*.{pdf,pptx,PDF,PPTX}', GLOB_BRACE) ?: [];
    $added = 0;
    foreach ($files as $path) {
        $file = basename($path);
        $exists = db()->prepare('SELECT id FROM fellow_modules WHERE doc_key = ? LIMIT 1');
        $exists->execute([$file]);
        if ($exists->fetch()) continue;
        // Order from a leading "Document_NN_" or "NN_" number; title from the rest.
        $order = 999; $name = $file;
        if (preg_match('/^Document[_ ]?(\d+)[_ ](.+)$/i', $file, $m)) { $order = (int) $m[1]; $name = $m[2]; }
        elseif (preg_match('/^(\d+)[_ ](.+)$/', $file, $m)) { $order = (int) $m[1]; $name = $m[2]; }
        $title = trim(preg_replace('/\s+/', ' ', str_replace(['_', '-'], ' ', preg_replace('/\.(pdf|pptx)$/i', '', $name))));
        $title = preg_replace('/\s*\(\d+\)$/', '', $title); // drop " (1)" dup suffix
        $lc = strtolower($file);
        $cat = 'Training & Playbooks';
        if (preg_match('/exam|certification/', $lc)) $cat = 'Certification';
        elseif (preg_match('/target|list|book|prospect|organizations|briefs|ranking/', $lc)) $cat = 'Prospect Target Lists';
        elseif (preg_match('/one_pager|onepager|pitch|prospectus|benefits|due_diligence|deck/', $lc)) $cat = 'Sponsor Collateral';
        db()->prepare('INSERT INTO fellow_modules (doc_key, category, title, doc_url, sort_order) VALUES (?,?,?,?,?)')
            ->execute([$file, $cat, mb_substr($title, 0, 240), 'academy/' . rawurlencode($file), $order]);
        $added++;
    }
    return $added;
}

/** Activity + pipeline stats for a Fellow across today / week / month / all-time. */
function fellow_performance(int $fellowId): array
{
    fellow_ops_ensure_schema();
    $periods = [
        'today' => 'DATE(created_at) = CURDATE()',
        'week' => 'created_at >= CURDATE() - INTERVAL 6 DAY',
        'month' => 'created_at >= CURDATE() - INTERVAL 29 DAY',
        'all' => '1=1',
    ];
    $out = [];
    foreach ($periods as $key => $where) {
        $s = db()->prepare("SELECT type, COUNT(*) n FROM fellow_activities WHERE fellow_user_id = ? AND $where GROUP BY type");
        $s->execute([$fellowId]);
        $c = [];
        foreach ($s->fetchAll() as $r) $c[(string) $r['type']] = (int) $r['n'];
        $out[$key] = $c;
    }
    $out['orgs'] = (int) (static function () use ($fellowId) { $q = db()->prepare('SELECT COUNT(*) FROM fellow_orgs WHERE fellow_user_id = ?'); $q->execute([$fellowId]); return $q->fetchColumn(); })();
    $q = db()->prepare("SELECT COALESCE(SUM(est_value),0) FROM fellow_orgs WHERE fellow_user_id = ? AND stage NOT IN ('closed_lost','not_interested','no_response')");
    $q->execute([$fellowId]); $out['pipeline'] = (int) $q->fetchColumn();
    $q2 = db()->prepare("SELECT COUNT(*) FROM fellow_orgs WHERE fellow_user_id = ? AND stage IN ('confirmed','paid')");
    $q2->execute([$fellowId]); $out['won'] = (int) $q2->fetchColumn();
    return $out;
}

/** Timestamped activity log entry (the backbone of the scorecard + timeline). */
function fellow_log(int $fellowId, ?int $orgId, string $type, string $detail = ''): void
{
    try {
        db()->prepare('INSERT INTO fellow_activities (fellow_user_id, org_id, type, detail) VALUES (?,?,?,?)')
            ->execute([$fellowId, $orgId ?: null, $type, mb_substr($detail, 0, 500) ?: null]);
    } catch (Throwable $e) { if (app_debug()) error_log('fellow_log: ' . $e->getMessage()); }
}

/** Normalized key for duplicate detection (lower-cased, alnum only). */
function fellow_name_key(string $name): string
{
    return preg_replace('/[^a-z0-9]/', '', strtolower(trim($name)));
}

/** Today's activity counts for a Fellow, keyed by type — powers the live scorecard. */
function fellow_scorecard(int $fellowId): array
{
    fellow_ops_ensure_schema();
    $stmt = db()->prepare(
        "SELECT type, COUNT(*) AS n FROM fellow_activities
         WHERE fellow_user_id = ? AND DATE(created_at) = CURDATE() GROUP BY type"
    );
    $stmt->execute([$fellowId]);
    $counts = [];
    foreach ($stmt->fetchAll() as $r) $counts[(string) $r['type']] = (int) $r['n'];
    // Per-Fellow targets if set, else the global default (fellow_user_id = 0).
    $tq = db()->prepare('SELECT * FROM fellow_targets WHERE fellow_user_id IN (?, 0) ORDER BY (fellow_user_id = ?) DESC LIMIT 1');
    $tq->execute([$fellowId, $fellowId]);
    $t = $tq->fetch() ?: [];
    return [
        'counts' => $counts,
        'targets' => [
            'orgs' => (int) ($t['orgs'] ?? 10), 'emails' => (int) ($t['emails'] ?? 10),
            'calls' => (int) ($t['calls'] ?? 5), 'linkedin' => (int) ($t['linkedin'] ?? 5),
            'follow_ups' => (int) ($t['follow_ups'] ?? 10),
        ],
    ];
}

/** Sample prospects a Fellow loaded to learn the tool are theirs alone — they
 *  must never reach a management number. Every admin-side aggregate filters on
 *  these fragments; activities join through the org so an org-less real
 *  activity is still counted. */
const FELLOW_REAL_ORG = 'is_demo = 0';
const FELLOW_REAL_ACT = 'LEFT JOIN fellow_orgs dorg ON dorg.id = a.org_id WHERE (dorg.id IS NULL OR dorg.is_demo = 0)';

/** Admin Command Center aggregates: today's team activity + pipeline value. */
function fellow_admin_summary(): array
{
    fellow_ops_ensure_schema();
    $today = static function (string $type): int {
        $s = db()->prepare("SELECT COUNT(*) FROM fellow_activities a " . FELLOW_REAL_ACT . " AND a.type = ? AND DATE(a.created_at) = CURDATE()");
        $s->execute([$type]);
        return (int) $s->fetchColumn();
    };
    $activeFellows = (int) db()->query("SELECT COUNT(DISTINCT a.fellow_user_id) FROM fellow_activities a " . FELLOW_REAL_ACT . " AND DATE(a.created_at) = CURDATE()")->fetchColumn();
    $totalPipeline = (int) db()->query("SELECT COALESCE(SUM(est_value),0) FROM fellow_orgs WHERE " . FELLOW_REAL_ORG . " AND stage NOT IN ('closed_lost','not_interested','no_response')")->fetchColumn();
    $newPipeline = (int) db()->query("SELECT COALESCE(SUM(est_value),0) FROM fellow_orgs WHERE " . FELLOW_REAL_ORG . " AND DATE(created_at) = CURDATE()")->fetchColumn();
    $proposalVal = (int) db()->query("SELECT COALESCE(SUM(est_value),0) FROM fellow_orgs WHERE " . FELLOW_REAL_ORG . " AND stage IN ('proposal_sent','negotiation')")->fetchColumn();
    $confirmedVal = (int) db()->query("SELECT COALESCE(SUM(est_value),0) FROM fellow_orgs WHERE " . FELLOW_REAL_ORG . " AND stage IN ('confirmed','paid')")->fetchColumn();
    return [
        'active_fellows' => $activeFellows,
        'prospects_added' => $today('research'),
        'emails' => $today('email'), 'calls' => $today('call'), 'linkedin' => $today('linkedin'),
        'follow_ups' => $today('follow_up'), 'meetings' => $today('meeting'), 'proposals' => $today('proposal'),
        'sponsors' => $today('sponsor'),
        'pipeline_total' => $totalPipeline, 'pipeline_new' => $newPipeline,
        'pipeline_proposal' => $proposalVal, 'pipeline_confirmed' => $confirmedVal,
    ];
}

/** Per-Fellow rollup for the admin team table. */
function fellow_admin_fellows(): array
{
    fellow_ops_ensure_schema();
    $rows = db()->query(
        "SELECT u.id, u.full_name, u.email,
                (SELECT COUNT(*) FROM fellow_orgs o WHERE o.fellow_user_id = u.id AND o.is_demo = 0) AS orgs,
                (SELECT COALESCE(SUM(o.est_value),0) FROM fellow_orgs o WHERE o.fellow_user_id = u.id AND o.is_demo = 0 AND o.stage NOT IN ('closed_lost','not_interested','no_response')) AS pipeline,
                (SELECT COUNT(*) FROM fellow_activities a LEFT JOIN fellow_orgs dorg ON dorg.id = a.org_id
                   WHERE a.fellow_user_id = u.id AND (dorg.id IS NULL OR dorg.is_demo = 0) AND DATE(a.created_at) = CURDATE()) AS today_activity,
                (SELECT COUNT(*) FROM fellow_orgs o WHERE o.fellow_user_id = u.id AND o.is_demo = 0 AND o.stage IN ('confirmed','paid')) AS won,
                (SELECT COUNT(*) FROM fellow_module_progress p WHERE p.fellow_user_id = u.id) AS modules_done
         FROM users u WHERE u.role = 'fellow' ORDER BY today_activity DESC, u.full_name ASC"
    )->fetchAll() ?: [];
    return $rows;
}

/* ==================== Press / Featured Media ("As Seen In") ==================== */

/** Self-healing table for the home Press widget (articles, videos, photos). */
function press_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec(
            "CREATE TABLE IF NOT EXISTS press_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                kind VARCHAR(20) NOT NULL DEFAULT 'website',
                title VARCHAR(200) NOT NULL,
                url VARCHAR(500) DEFAULT NULL,
                thumbnail_url VARCHAR(500) DEFAULT NULL,
                source_name VARCHAR(120) DEFAULT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        /* Columns for the /references page: one library feeds both the home popup and that page. */
        $have = array_column(db()->query('SHOW COLUMNS FROM press_items')->fetchAll(), 'Field');
        $add = [
            'ref_group'    => "VARCHAR(20) NOT NULL DEFAULT ''",
            'ref_order'    => 'INT NOT NULL DEFAULT 0',
            'ref_key'      => 'VARCHAR(80) DEFAULT NULL',
            'description'  => 'TEXT DEFAULT NULL',
            'published_on' => 'VARCHAR(10) DEFAULT NULL',
            'date_label'   => 'VARCHAR(120) DEFAULT NULL',
            'cta'          => 'VARCHAR(60) DEFAULT NULL',
            'show_home'    => 'TINYINT(1) NOT NULL DEFAULT 1',
        ];
        foreach ($add as $col => $def) {
            if (!in_array($col, $have, true)) db()->exec("ALTER TABLE press_items ADD COLUMN $col $def");
        }
        press_seed_references();
    } catch (Throwable $e) { if (app_debug()) error_log('press_ensure_schema: ' . $e->getMessage()); }
    $ready = true;
}

/** One-time move of the /references page into press_items. Runs once, so entries the
 *  admin later deletes or edits are never brought back. */
function press_seed_references(): void
{
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_meta (meta_key VARCHAR(64) NOT NULL PRIMARY KEY, meta_value VARCHAR(255) DEFAULT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    if ($pdo->query("SELECT 1 FROM app_meta WHERE meta_key = 'references_seeded'")->fetchColumn()) return;
    if (!$pdo->query("SELECT GET_LOCK('fc_refs_seed', 5)")->fetchColumn()) return;
    try {
        if ($pdo->query("SELECT 1 FROM app_meta WHERE meta_key = 'references_seeded'")->fetchColumn()) return;
        $pdo->beginTransaction();
        // Articles already added in admin are published coverage: list them under Media.
        $pdo->exec("UPDATE press_items SET ref_group = 'media' WHERE ref_group = '' AND is_active = 1 AND kind IN ('website','youtube')");
        $ins = $pdo->prepare('INSERT INTO press_items (kind, ref_key, ref_group, title, source_name, date_label, published_on, description, url, cta, ref_order, show_home, is_active) VALUES (\'website\',?,?,?,?,?,?,?,?,?,?,0,1)');
        $dup = $pdo->prepare('SELECT 1 FROM press_items WHERE url = ?');
        foreach (require __DIR__ . '/references_seed.php' as $r) {
            $dup->execute([$r[7]]);
            if ($dup->fetchColumn()) continue;
            $ins->execute(array_map(static fn($v) => $v === '' ? null : $v, $r));
        }
        $pdo->exec("INSERT INTO app_meta (meta_key, meta_value) VALUES ('references_seeded', '1')");
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('fc_refs_seed')");
    }
}

/** Public entries for the /references page, in the admin's chosen order. */
function press_public_references(): array
{
    press_ensure_schema();
    return db()->query(
        "SELECT id, ref_key, ref_group, title, url, source_name, description, published_on, date_label, cta
         FROM press_items WHERE is_active = 1 AND ref_group <> '' ORDER BY ref_order ASC, published_on DESC, id DESC"
    )->fetchAll() ?: [];
}

/** Validated column values from an admin save, in the order of PRESS_COLUMNS. */
function press_input(array $b): array
{
    $text = static fn(string $k, int $max) => mb_substr(trim(field($b, $k)), 0, $max) ?: null;
    $title = (string) $text('title', 200);
    if ($title === '') json(['error' => 'Title is required.'], 422);
    $url = (string) $text('url', 500);
    if ($url !== '' && !preg_match('~^(https?://|/)~i', $url)) json(['error' => 'The link must start with http:// or https://'], 422);
    $group = field($b, 'ref_group');
    if (!in_array($group, ['government', 'media', 'directory'], true)) $group = '';
    if ($group !== '' && $url === '') json(['error' => 'Press & Records entries need a link to the original source.'], 422);
    $date = (string) $text('published_on', 10);
    if ($date !== '' && !preg_match('/^\d{4}-\d{2}(-\d{2})?$/', $date)) json(['error' => 'Date must look like 2026-12-31.'], 422);
    return [
        $text('kind', 20) ?? 'website', $title, $url ?: null, $text('thumbnail_url', 500), $text('source_name', 120),
        (int) ($b['sort_order'] ?? 0), empty($b['is_active']) ? 0 : 1,
        $group, $text('description', 2000), $date ?: null, $text('date_label', 120), $text('cta', 60),
        empty($b['show_home']) ? 0 : 1,
    ];
}
const PRESS_COLUMNS = ['kind', 'title', 'url', 'thumbnail_url', 'source_name', 'sort_order', 'is_active',
    'ref_group', 'description', 'published_on', 'date_label', 'cta', 'show_home'];

/** Position for an entry that has just joined a section: the top of it. */
function press_top_order(string $group): int
{
    $q = db()->prepare('SELECT COALESCE(MIN(ref_order), 10) - 10 FROM press_items WHERE ref_group = ?');
    $q->execute([$group]);
    return (int) $q->fetchColumn();
}

/** Extract a YouTube video id from any common YouTube URL form. */
function press_youtube_id(string $url): ?string
{
    if (preg_match('~(?:youtube\.com/(?:watch\?v=|embed/|shorts/)|youtu\.be/)([\w-]{11})~', $url, $m)) return $m[1];
    return null;
}

/** Resolve a URL into {kind, thumbnail, title, source} — YouTube derived directly,
 *  everything else via a best-effort og:image / og:title scrape. */
function press_resolve(string $url): array
{
    $url = trim($url);
    $out = ['kind' => 'website', 'thumbnail' => '', 'title' => '', 'source' => '', 'description' => '', 'date' => ''];
    if ($url === '') return $out;

    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $out['source'] = preg_replace('/^www\./', '', $host);

    $yt = press_youtube_id($url);
    if ($yt) {
        $out['kind'] = 'youtube';
        $out['thumbnail'] = 'https://img.youtube.com/vi/' . $yt . '/hqdefault.jpg';
        $out['source'] = 'YouTube';
    } elseif (str_contains($host, 'instagram.com')) {
        $out['kind'] = 'instagram';
        $out['source'] = 'Instagram';
    }

    // Best-effort og: scrape for the thumbnail/title (skipped for YouTube — already have it).
    if ($out['kind'] !== 'youtube') {
        try {
            $html = press_fetch_url($url);
            if ($html !== '') {
                if (preg_match('/<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)
                    || preg_match('/<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']/i', $html, $m)) {
                    $out['thumbnail'] = html_entity_decode($m[1], ENT_QUOTES);
                }
                if (preg_match('/<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $t)) {
                    $out['title'] = html_entity_decode($t[1], ENT_QUOTES);
                } elseif (preg_match('/<title[^>]*>([^<]+)<\/title>/i', $html, $t)) {
                    $out['title'] = trim(html_entity_decode($t[1], ENT_QUOTES));
                }
                if (preg_match('/<meta[^>]+(?:property|name)=["\'](?:og:)?description["\'][^>]+content="([^"]*)"/i', $html, $d)) {
                    $out['description'] = trim(html_entity_decode($d[1], ENT_QUOTES));
                }
                if (preg_match('/(?:article:published_time["\'][^>]+content=["\']|"datePublished"\s*:\s*")(\d{4}-\d{2}-\d{2})/i', $html, $p)) {
                    $out['date'] = $p[1];
                }
            }
        } catch (Throwable $e) { if (app_debug()) error_log('press_resolve scrape: ' . $e->getMessage()); }
    }
    return $out;
}

/** Fetch a URL's HTML with a short timeout + browser UA (best-effort, never throws). */
function press_fetch_url(string $url): string
{
    if (!preg_match('~^https?://~i', $url)) return '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4,
            CURLOPT_TIMEOUT => 7, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; FrantzCoutardBot/1.0)',
            CURLOPT_RANGE => '0-200000',
        ]);
        $body = (string) curl_exec($ch);
        curl_close($ch);
        return $body;
    }
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => 7, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
        return (string) @file_get_contents($url, false, $ctx, 0, 200000);
    }
    return '';
}

/** Public list of active press items for the home widget. */
function press_public_items(): array
{
    press_ensure_schema();
    return db()->query(
        "SELECT id, kind, title, url, thumbnail_url, source_name FROM press_items WHERE is_active = 1 AND show_home = 1 ORDER BY sort_order ASC, id DESC"
    )->fetchAll() ?: [];
}

/** Attribute a newly-registered user to a referrer's code (partner referral).
 *  First non-empty code wins; a user is never attributed to their own code. Codes are
 *  normalized to upper-case to match the generated ecosystem/partner codes. */
function attribute_referral(int $userId, ?string $code): void
{
    $code = strtoupper(trim((string) $code));
    if ($code === '' || $userId <= 0) return;
    referral_ensure_schema();
    try {
        // Ignore self-referral (the code belongs to this same user's ecosystem account).
        $own = db()->prepare('SELECT 1 FROM ecosystem_accounts WHERE user_id = ? AND UPPER(referral_code) = ? LIMIT 1');
        $own->execute([$userId, $code]);
        if ($own->fetchColumn()) return;
        // L6: also block cross-role self-referral — the same person (same email) using a
        // code that belongs to ANOTHER of their own accounts in a different role.
        $cross = db()->prepare(
            'SELECT 1 FROM ecosystem_accounts ea
               JOIN users owner ON owner.id = ea.user_id
               JOIN users me ON me.id = ?
             WHERE UPPER(ea.referral_code) = ? AND LOWER(owner.email) = LOWER(me.email) LIMIT 1'
        );
        $cross->execute([$userId, $code]);
        if ($cross->fetchColumn()) return;
        db()->prepare(
            "UPDATE users SET referred_by_code = ?
             WHERE id = ? AND (referred_by_code IS NULL OR referred_by_code = '')"
        )->execute([mb_substr($code, 0, 24), $userId]);
    } catch (Throwable $e) {
        if (app_debug()) error_log('attribute_referral: ' . $e->getMessage());
    }
}

/** Count everyone a partner code referred, grouped by role — powers the Partner dashboard. */
/** The people a partner's referral code brought in (name + role + join date). */
function ecosystem_referral_list(string $code, int $limit = 100): array
{
    $code = strtoupper(trim($code));
    if ($code === '') return [];
    referral_ensure_schema();
    $s = db()->prepare('SELECT full_name, role, created_at FROM users WHERE UPPER(referred_by_code) = ? ORDER BY created_at DESC LIMIT ' . max(1, (int) $limit));
    $s->execute([$code]);
    return array_map(static fn(array $r): array => [
        'name' => (string) ($r['full_name'] ?? 'Member'),
        'role' => (string) ($r['role'] ?? ''),
        'joined_ts' => isset($r['created_at']) ? (int) strtotime((string) $r['created_at']) : 0,
    ], $s->fetchAll());
}

function ecosystem_referral_breakdown(string $code): array
{
    $code = strtoupper(trim($code));
    if ($code === '') return ['total' => 0, 'by_role' => (object) []];
    referral_ensure_schema();
    $s = db()->prepare('SELECT role, COUNT(*) c FROM users WHERE UPPER(referred_by_code) = ? GROUP BY role');
    $s->execute([$code]);
    $by = []; $total = 0;
    foreach ($s->fetchAll() as $r) { $by[(string) $r['role']] = (int) $r['c']; $total += (int) $r['c']; }
    return ['total' => $total, 'by_role' => $by ?: (object) []];
}

/* ---- Admin side of the shared ecosystem features ---- */
function ecosystem_accounts_list(): array
{
    ecosystem_shared_ensure_schema();
    // Ecosystem accounts + business accounts, so admin can issue documents to any of them.
    $rows = db()->query("SELECT ea.user_id, ea.role, ea.org_name, u.email, u.approval_status, ea.public_listed, ea.details FROM ecosystem_accounts ea JOIN users u ON u.id = ea.user_id")->fetchAll() ?: [];
    // Expose whether they have a logo + their public-listing flag (partner/sponsor only).
    $rows = array_map(static function (array $r): array {
        $d = json_decode((string) ($r['details'] ?? ''), true);
        if (!is_array($d)) $d = [];
        $r['logo_url'] = trim((string) ($d['logo_url'] ?? '')) ?: null;
        $r['has_logo'] = $r['logo_url'] !== null;
        $r['public_listed'] = (int) ($r['public_listed'] ?? 0);
        // Admin-set public presentation overrides (fall back to the account's own type).
        $r['public_type'] = trim((string) ($d['public_type'] ?? $d['partner_type'] ?? '')) ?: null;
        $r['public_featured'] = !empty($d['public_featured']) ? 1 : 0;
        unset($r['details']);
        return $r;
    }, $rows);
    try {
        business_ensure_schema();
        $biz = db()->query("SELECT ba.user_id, 'business' AS role, ba.business_name AS org_name, u.email, u.approval_status FROM business_accounts ba JOIN users u ON u.id = ba.user_id")->fetchAll() ?: [];
        foreach ($biz as &$b) { $b['has_logo'] = false; $b['public_listed'] = 0; $b['logo_url'] = null; $b['public_type'] = null; $b['public_featured'] = 0; } unset($b);
        $rows = array_merge($rows, $biz);
    } catch (Throwable $e) { if (app_debug()) error_log('ecosystem_accounts_list business: ' . $e->getMessage()); }
    usort($rows, static fn($a, $b) => [$a['role'], $a['org_name']] <=> [$b['role'], $b['org_name']]);
    return $rows;
}
function ecosystem_requests_all(): array
{
    ecosystem_shared_ensure_schema();
    $rows = db()->query("SELECT r.*, UNIX_TIMESTAMP(r.created_at) AS created_ts, ea.org_name FROM ecosystem_requests r LEFT JOIN ecosystem_accounts ea ON ea.user_id = r.user_id ORDER BY (r.status = 'pending') DESC, r.created_at DESC")->fetchAll() ?: [];
    return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'user_id' => (int) $r['user_id'], 'org_name' => (string) ($r['org_name'] ?? ('User #' . $r['user_id'])), 'role' => $r['role'], 'req_type' => $r['req_type'], 'message' => (string) ($r['message'] ?? ''), 'status' => $r['status'], 'admin_note' => (string) ($r['admin_note'] ?? ''), 'created_ts' => (int) $r['created_ts']], $rows);
}

/** Full profile of an ecosystem OR business account (admin view) — everything the
 *  admin needs about the person/org behind a request. */
function ecosystem_admin_account_profile(int $userId): array
{
    $s = db()->prepare('SELECT id, full_name, email, role, approval_status, created_at, referred_by_code FROM users WHERE id = ? LIMIT 1');
    $s->execute([$userId]);
    $user = $s->fetch();
    if (!$user) json(['error' => 'Account not found.'], 404);
    $role = (string) $user['role'];
    $profile = [];
    if (in_array($role, ecosystem_roles(), true)) {
        $acc = ecosystem_account_for_user($userId);
        if ($acc) $profile = [
            'org_name' => $acc['org_name'], 'contact_name' => $acc['contact_name'], 'contact_phone' => $acc['contact_phone'],
            'website' => $acc['website'], 'about' => $acc['about'], 'details' => $acc['details'] ?: (object) [],
            'referral_code' => $acc['referral_code'] ?? null,
        ];
    } elseif ($role === 'business') {
        $acc = business_account_for_user($userId);
        if ($acc) $profile = [
            'org_name' => $acc['business_name'], 'category' => $acc['category'], 'borough' => $acc['borough'],
            'contact_name' => $acc['contact_name'], 'contact_phone' => $acc['contact_phone'], 'website' => $acc['website'], 'about' => $acc['about'],
        ];
    }
    ecosystem_shared_ensure_schema();
    $rc = db()->prepare('SELECT COUNT(*) FROM ecosystem_requests WHERE user_id = ?'); $rc->execute([$userId]);
    $dc = db()->prepare('SELECT COUNT(*) FROM ecosystem_documents WHERE user_id = ?'); $dc->execute([$userId]);
    $ac = db()->prepare('SELECT COUNT(*) FROM ecosystem_assignments WHERE user_id = ?'); $ac->execute([$userId]);
    return [
        'user' => [
            'id' => (int) $user['id'], 'full_name' => (string) $user['full_name'], 'email' => (string) $user['email'],
            'role' => $role, 'approval_status' => (string) $user['approval_status'], 'created_at' => $user['created_at'],
            'referred_by_code' => $user['referred_by_code'] ?? null,
        ],
        'profile' => $profile,
        'stats' => ['requests' => (int) $rc->fetchColumn(), 'documents' => (int) $dc->fetchColumn(), 'assignments' => (int) $ac->fetchColumn()],
    ];
}
function ecosystem_request_update(int $id, string $status, string $note, int $adminId): void
{
    ecosystem_shared_ensure_schema();
    if (!in_array($status, ['pending', 'approved', 'declined', 'info_needed'], true)) json(['error' => 'Invalid status.'], 422);
    // A reason is mandatory when declining (and when asking for more info, so the
    // applicant always knows what to do) — the requester sees it in their dashboard.
    if ($status === 'declined' && trim($note) === '') json(['error' => 'A reason is required when declining a request.'], 422);
    if ($status === 'info_needed' && trim($note) === '') json(['error' => 'Please write what information you need from the applicant.'], 422);
    // Look up the owner + request type first so we can notify them (Feature E).
    $own = db()->prepare('SELECT user_id, req_type FROM ecosystem_requests WHERE id = ? LIMIT 1');
    $own->execute([$id]);
    $req = $own->fetch();
    db()->prepare('UPDATE ecosystem_requests SET status = ?, admin_note = ?, reviewed_by_user_id = ?, reviewed_at = NOW() WHERE id = ?')->execute([$status, mb_substr($note, 0, 2000) ?: null, $adminId, $id]);
    if ($req && $status !== 'pending') {
        $label = ['approved' => 'approved', 'declined' => 'declined', 'info_needed' => 'needs more information'][$status] ?? $status;
        $body = "Your request (" . (string) $req['req_type'] . ") has been $label by the program team." . ($note !== '' ? "\n\nNote: " . $note : '');
        ecosystem_notify_user((int) $req['user_id'], 'Update on your request', $body);
    }
}
function ecosystem_document_add(int $userId, string $role, string $docType, string $label, string $url): void
{
    ecosystem_shared_ensure_schema();
    db()->prepare('INSERT INTO ecosystem_documents (user_id, role, doc_type, label, file_url) VALUES (?,?,?,?,?)')
        ->execute([$userId, $role, mb_substr($docType, 0, 40) ?: 'document', mb_substr($label, 0, 160) ?: 'Document', mb_substr($url, 0, 400)]);
}
function ecosystem_document_delete(int $id): void { ecosystem_shared_ensure_schema(); db()->prepare('DELETE FROM ecosystem_documents WHERE id = ?')->execute([$id]); }
function ecosystem_announcement_add(string $audience, string $title, string $body, string $mediaUrl = ''): void
{
    ecosystem_shared_ensure_schema();
    $audience = in_array($audience, ['all', 'sponsor', 'partner', 'media', 'volunteer', 'business', 'community', 'student', 'parent', 'school', 'teacher', 'judge', 'fellow', 'member'], true) ? $audience : 'all';
    $media = preg_match('#^(/api/uploads/|https?://)#', $mediaUrl) ? mb_substr($mediaUrl, 0, 300) : null;
    db()->prepare('INSERT INTO ecosystem_announcements (audience, title, body, media_url) VALUES (?,?,?,?)')->execute([$audience, mb_substr($title, 0, 180), mb_substr($body, 0, 4000) ?: null, $media]);
}
function ecosystem_announcements_all(): array
{
    ecosystem_shared_ensure_schema();
    return array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'audience' => $r['audience'], 'title' => $r['title'], 'body' => (string) ($r['body'] ?? ''), 'media_url' => (string) ($r['media_url'] ?? ''), 'created_ts' => (int) $r['created_ts']], db()->query('SELECT *, UNIX_TIMESTAMP(created_at) AS created_ts FROM ecosystem_announcements ORDER BY created_at DESC')->fetchAll() ?: []);
}
function ecosystem_announcement_delete(int $id): void { ecosystem_shared_ensure_schema(); db()->prepare('DELETE FROM ecosystem_announcements WHERE id = ?')->execute([$id]); }

/* ==================== Demo one-click login (presentations) ==================== */

/**
 * Demo mode lets anyone sign in as a ready-made account for any role from the
 * /demo page — for live presentations. It is an unauthenticated one-click login,
 * so it defaults to OFF (endpoints 404) and must be explicitly enabled with
 * DEMO_MODE=on in api/.env — e.g. on staging for presentations, never on the
 * public production site.
 */
function demo_mode_enabled(): bool
{
    $v = strtolower((string) env('DEMO_MODE', 'off'));
    return in_array($v, ['on', '1', 'true', 'yes'], true);
}

/** Ordered role => label list for the demo page. */
function demo_roles(): array
{
    return [
        'admin' => 'Admin — Mission Control',
        'school' => 'School / Principal',
        'teacher' => 'Teacher',
        'student' => 'Student',
        'parent' => 'Parent',
        'judge' => 'Judge',
        'business' => 'Business',
        'sponsor' => 'Sponsor',
        'partner' => 'Partner',
        'media' => 'Media',
        'volunteer' => 'Volunteer',
        'fellow' => 'Fellow — Research Workspace',
        'member' => 'Community Member',
    ];
}

function demo_email(string $role): string { return 'demo.' . $role . '@frantzcoutard.demo'; }

/** Ensure an approved demo user for a role exists; returns the full user row. */
function demo_user(string $role, string $name): array
{
    $pdo = db();
    $email = demo_email($role);
    $hash = password_hash('demo1234', PASSWORD_DEFAULT);
    $find = $pdo->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $find->execute([$email]);
    if ($find->fetch()) {
        $pdo->prepare("UPDATE users SET full_name=?, role=?, password_hash=?, approval_status='approved', email_verified_at=COALESCE(email_verified_at, NOW()) WHERE email=?")
            ->execute([$name, $role, $hash, $email]);
    } else {
        $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role, approval_status, email_verified_at) VALUES (?,?,?,?,'approved',NOW())")
            ->execute([$name, $email, $hash, $role]);
    }
    $find->execute([$email]);
    return $find->fetch();
}

/** Create/ensure every demo account + supporting entities (idempotent, once per request). */
function demo_ensure_accounts(): void
{
    static $ready = false;
    if ($ready) return;
    roles_ensure_enum();
    $pdo = db();

    demo_user('admin', 'Demo Admin');
    demo_user('member', 'Demo Member');

    // Business
    business_ensure_schema();
    $biz = demo_user('business', 'Demo Business Owner');
    $pdo->prepare(
        "INSERT INTO business_accounts (user_id, business_name, category, borough, contact_name, contact_phone, website, about)
         VALUES (?, 'Demo Cafe', 'Food & Beverage', 'Brooklyn', 'Demo Business Owner', '718-555-0100', 'https://example.com', 'A demo business account for presentations.')
         ON DUPLICATE KEY UPDATE business_name=VALUES(business_name)"
    )->execute([(int) $biz['id']]);

    // Ecosystem roles
    ecosystem_ensure_schema();
    $eco = [
        'sponsor' => ['Demo Sponsor Fund', ['tier' => 'Founding', 'recognition_level' => 'Gold', 'logo_url' => '']],
        'partner' => ['Demo Chamber of Commerce', ['partner_type' => 'Chamber of Commerce', 'logo_url' => '']],
        'media' => ['Demo News Network', ['outlet' => 'Demo News', 'beat' => 'Education']],
        'volunteer' => ['Demo Volunteer', ['volunteer_type' => 'Mentor', 'areas' => 'Business, Marketing', 'availability' => 'Weekends']],
    ];
    foreach ($eco as $role => $cfg) {
        $u = demo_user($role, 'Demo ' . ucfirst($role));
        $pdo->prepare(
            "INSERT INTO ecosystem_accounts (user_id, role, org_name, contact_name, website, details, referral_code)
             VALUES (?,?,?,?, 'https://example.com', ?, ?)
             ON DUPLICATE KEY UPDATE org_name=VALUES(org_name), details=VALUES(details)"
        )->execute([(int) $u['id'], $role, $cfg[0], 'Demo ' . ucfirst($role), json_encode($cfg[1]), ecosystem_generate_ref_code()]);
    }

    // Judge
    new_school_judge_ensure_schema();
    $judge = demo_user('judge', 'Demo Judge');
    $pdo->prepare("INSERT INTO new_school_judges (user_id, display_name) VALUES (?, 'Demo Judge') ON DUPLICATE KEY UPDATE display_name=VALUES(display_name)")
        ->execute([(int) $judge['id']]);

    // Youth Community Impact Fellow — research workspace, pre-seeded so the demo
    // dashboard shows sample entries + an open assignment.
    research_ensure_schema();
    ecosystem_shared_ensure_schema();
    $fellow = demo_user('fellow', 'Demo Fellow');
    $fid = (int) $fellow['id'];
    if ((int) $pdo->query('SELECT COUNT(*) FROM research_entries WHERE fellow_user_id = ' . $fid)->fetchColumn() === 0) {
        $seed = [
            ['school_contact', 'P.S. 154 Harriet Tubman School', 'Queens', 'Jane Principal', 'admin@ps154.demo', '718-555-0100'],
            ['partner_prospect', 'Queens YMCA', 'Queens', 'Program Director', 'info@queensymca.demo', ''],
            ['funder', 'Demo Community Foundation', 'New York', '', 'grants@democcf.demo', ''],
            ['content_creator', '@PositiveYouthNYC', 'Instagram', '', '', ''],
            ['research_note', 'Youth employment trends 2026', '', '', '', ''],
        ];
        $ins = $pdo->prepare('INSERT INTO research_entries (fellow_user_id, category, title, location, contact_name, email, phone, notes) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($seed as $s) $ins->execute([$fid, $s[0], $s[1], $s[2], $s[3], $s[4], $s[5], 'Demo sample entry.']);
    }
    if ((int) $pdo->query("SELECT COUNT(*) FROM ecosystem_assignments WHERE user_id = $fid AND role = 'fellow'")->fetchColumn() === 0) {
        $pdo->prepare("INSERT INTO ecosystem_assignments (user_id, role, title, detail, status) VALUES (?, 'fellow', 'Verify 25 Queens schools', 'Find and verify contact info for 25 public schools in Queens, then enter each under School Contacts.', 'active')")
            ->execute([$fid]);
    }

    // School → Teacher → Student → Parent chain (all fully approved)
    $school = demo_user('school', 'Demo Principal');
    $sid = (int) ($pdo->query('SELECT id FROM new_school_schools WHERE user_id = ' . (int) $school['id'])->fetchColumn() ?: 0);
    if ($sid === 0) {
        $pdo->prepare(
            "INSERT INTO new_school_schools (user_id, school_name, school_address, school_district, main_phone, principal_name, administrator_name, administrator_email, administrator_phone, status, origin, claim_status)
             VALUES (?, 'Demo Academy', '1 Demo Street, New York, NY', 'Demo District', '212-555-0000', 'Demo Principal', 'Demo Principal', ?, '212-555-0000', 'approved', 'principal', 'claimed')"
        )->execute([(int) $school['id'], demo_email('school')]);
        $sid = (int) $pdo->lastInsertId();
    } else {
        $pdo->prepare("UPDATE new_school_schools SET status='approved' WHERE id=?")->execute([$sid]);
    }

    $teacher = demo_user('teacher', 'Demo Teacher');
    $tid = (int) ($pdo->query('SELECT id FROM new_school_teachers WHERE user_id = ' . (int) $teacher['id'])->fetchColumn() ?: 0);
    if ($tid === 0) {
        $pdo->prepare(
            "INSERT INTO new_school_teachers (user_id, school_id, teacher_full_name, school_email, phone_number, role_department, grade_level_supported, status)
             VALUES (?,?, 'Demo Teacher', ?, '212-555-0001', 'STEM', '9-12', 'approved')"
        )->execute([(int) $teacher['id'], $sid, demo_email('teacher')]);
        $tid = (int) $pdo->lastInsertId();
    } else {
        $pdo->prepare("UPDATE new_school_teachers SET school_id=?, status='approved' WHERE id=?")->execute([$sid, $tid]);
    }

    $student = demo_user('student', 'Demo Student');
    $stid = (int) ($pdo->query('SELECT id FROM new_school_students WHERE user_id = ' . (int) $student['id'])->fetchColumn() ?: 0);
    if ($stid === 0) {
        $pdo->prepare(
            "INSERT INTO new_school_students
                (user_id, school_id, teacher_id, participant_id, qr_token, qr_url, referral_code, full_name, student_username, age, date_of_birth, email, phone_number, home_address, school_name, grade_level, parent_name, parent_phone, parent_email, parent_consent_status, school_approval_status, teacher_approval_status, submission_status, overall_status)
             VALUES (?,?,?,?,?,?,?, 'Demo Student', 'demo_student', 16, '2009-01-01', ?, '212-555-0002', '1 Demo Street, New York, NY', 'Demo Academy', '11th Grade', 'Demo Parent', '212-555-0003', ?, 'approved','approved','approved','eligible','eligible_to_submit')"
        )->execute([
            (int) $student['id'], $sid, $tid,
            new_school_generate_participant_id(), new_school_generate_qr_token(), new_school_qr_url(new_school_generate_qr_token()),
            new_school_generate_referral_code(), demo_email('student'), demo_email('parent'),
        ]);
        $stid = (int) $pdo->lastInsertId();
    } else {
        $pdo->prepare("UPDATE new_school_students SET school_id=?, teacher_id=?, parent_consent_status='approved', school_approval_status='approved', teacher_approval_status='approved', overall_status='eligible_to_submit' WHERE id=?")
            ->execute([$sid, $tid, $stid]);
    }

    $parent = demo_user('parent', 'Demo Parent');
    $hasParent = (int) ($pdo->query('SELECT COUNT(*) FROM new_school_parents WHERE user_id = ' . (int) $parent['id'])->fetchColumn());
    if ($hasParent === 0) {
        // Guard the UNIQUE student_id: only link if this student has no parent yet.
        $studentTaken = (int) $pdo->query('SELECT COUNT(*) FROM new_school_parents WHERE student_id = ' . $stid)->fetchColumn();
        if ($studentTaken === 0) {
            $linkCol = (bool) $pdo->query("SHOW COLUMNS FROM new_school_parents LIKE 'link_status'")->fetchColumn();
            if ($linkCol) {
                $pdo->prepare(
                    "INSERT INTO new_school_parents (user_id, student_id, parent_full_name, relationship_to_student, phone_number, email, home_address, consent_checked, digital_signature, link_status, approved_at)
                     VALUES (?,?, 'Demo Parent', 'Parent', '212-555-0003', ?, '1 Demo Street, New York, NY', 1, 'Demo Parent', 'approved', NOW())"
                )->execute([(int) $parent['id'], $stid, demo_email('parent')]);
            } else {
                $pdo->prepare(
                    "INSERT INTO new_school_parents (user_id, student_id, parent_full_name, relationship_to_student, phone_number, email, home_address, consent_checked, digital_signature, approved_at)
                     VALUES (?,?, 'Demo Parent', 'Parent', '212-555-0003', ?, '1 Demo Street, New York, NY', 1, 'Demo Parent', NOW())"
                )->execute([(int) $parent['id'], $stid, demo_email('parent')]);
            }
        }
    }

    $ready = true;
}

/** Public list of demo accounts for the /demo page. */
function demo_accounts_list(): array
{
    demo_ensure_accounts();
    $out = [];
    foreach (demo_roles() as $role => $label) {
        $out[] = ['role' => $role, 'label' => $label, 'email' => demo_email($role)];
    }
    return $out;
}

/** Log in as the demo account for a role; returns the sanitized user. */
function demo_login(string $role): array
{
    if (!array_key_exists($role, demo_roles())) json(['error' => 'Unknown demo role.'], 404);
    demo_ensure_accounts();
    $stmt = db()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $stmt->execute([demo_email($role)]);
    $user = $stmt->fetch();
    if (!$user) json(['error' => 'Demo account unavailable.'], 500);
    return login_user($user);
}

/**
 * Editable challenge timeline (milestones shown on the public New School page).
 * Stored as JSON in new_school_settings['challenge_timeline']; falls back to the
 * default schedule when an admin hasn't customized it yet.
 */
function ns_challenge_timeline(): array
{
    $raw = ns_setting_get('challenge_timeline', '');
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $out = [];
            foreach ($decoded as $m) {
                if (!is_array($m)) continue;
                $phase = trim((string) ($m['phase'] ?? ''));
                $when = trim((string) ($m['when'] ?? ''));
                if ($phase === '' && $when === '') continue;
                $out[] = ['phase' => $phase, 'when' => $when, 'highlight' => !empty($m['highlight'])];
            }
            if ($out) return $out;
        }
    }
    /* Shown until an admin saves their own. The close and winner dates are read
       from the same settings the countdown and the overview use, so the default
       timeline can no longer say one thing while the countdown says another. */
    $fmt = static function (string $ymd, string $fallback): string {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        return $d ? $d->format('F j, Y') : $fallback;
    };
    return [
        ['phase' => 'Registration & Final Submissions Close', 'when' => $fmt(ns_submission_deadline(), 'March 31, 2027'), 'highlight' => false],
        ['phase' => 'Judging Period',                         'when' => 'April 1–30, 2027',         'highlight' => false],
        ['phase' => '🏆 Winners Announced',                    'when' => $fmt(ns_winners_announced_date(), 'May 12, 2027'), 'highlight' => true],
        ['phase' => '🎓 Awards Ceremony',                      'when' => 'Thursday, May 27, 2027',   'highlight' => false],
    ];
}

/** Validate + persist a timeline (array of {phase, when, highlight}). Returns the saved list. */
function ns_challenge_timeline_save(array $items): array
{
    $clean = [];
    foreach ($items as $m) {
        if (!is_array($m)) continue;
        $phase = trim((string) ($m['phase'] ?? ''));
        $when = trim((string) ($m['when'] ?? ''));
        if ($phase === '' && $when === '') continue;
        $clean[] = ['phase' => mb_substr($phase, 0, 120), 'when' => mb_substr($when, 0, 120), 'highlight' => !empty($m['highlight'])];
        if (count($clean) >= 20) break;
    }
    // JSON_INVALID_UTF8_SUBSTITUTE: never fail (and silently wipe the setting) on a
    // stray byte; JSON_UNESCAPED_UNICODE keeps en-dashes/emoji readable in storage.
    $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) {
        $json = json_encode($clean); // last-resort fallback
    }
    ns_setting_set('challenge_timeline', $json !== false ? $json : '[]');
    return ns_challenge_timeline();
}

/** True when this judge has any active (non-recused) assignments. */
function new_school_judge_has_assignments(int $judgeUserId): bool
{
    new_school_workflow_ensure_schema();
    $stmt = db()->prepare("SELECT 1 FROM new_school_judge_assignments WHERE judge_user_id = ? AND status = 'assigned' LIMIT 1");
    $stmt->execute([$judgeUserId]);
    return (bool) $stmt->fetchColumn();
}

/**
 * Every judge can review every submitted project automatically — no assignment
 * needed. The only thing that blocks a judge is an explicit self-recusal
 * (conflict of interest) on that submission.
 */
function new_school_judge_can_review(int $judgeUserId, int $submissionId): bool
{
    new_school_workflow_ensure_schema();
    $stmt = db()->prepare('SELECT status FROM new_school_judge_assignments WHERE judge_user_id = ? AND submission_id = ? LIMIT 1');
    $stmt->execute([$judgeUserId, $submissionId]);
    return $stmt->fetchColumn() !== 'recused';
}

/**
 * Rank submissions by Final Competition Score with the official tie-breakers
 * (Solution → Community → Creativity → Problem → Presentation, by average judge
 * category score). Returns rows with final/automatic/judge_average + rank.
 */
function new_school_final_results(): array
{
    new_school_judge_ensure_schema();
    $rows = db()->query(
        "SELECT sub.id AS submission_id, sub.student_id, s.full_name AS student_name, s.participant_id, s.school_name,
                AVG(CASE WHEN js.status='submitted' THEN js.total END) AS judge_avg,
                AVG(CASE WHEN js.status='submitted' THEN js.solution END) AS avg_solution,
                AVG(CASE WHEN js.status='submitted' THEN js.community_impact END) AS avg_community,
                AVG(CASE WHEN js.status='submitted' THEN js.creativity END) AS avg_creativity,
                AVG(CASE WHEN js.status='submitted' THEN js.problem END) AS avg_problem,
                AVG(CASE WHEN js.status='submitted' THEN js.presentation END) AS avg_presentation
         FROM new_school_submissions sub
         INNER JOIN new_school_students s ON s.id = sub.student_id
         LEFT JOIN new_school_judge_scores js ON js.submission_id = sub.id
         WHERE sub.status <> 'draft'
         GROUP BY sub.id, sub.student_id, s.full_name, s.participant_id, s.school_name"
    )->fetchAll() ?: [];

    foreach ($rows as &$r) {
        $auto = new_school_dashboard_points((int) $r['student_id'])['total'];
        $avg = $r['judge_avg'] !== null ? round((float) $r['judge_avg'], 2) : null;
        $r['automatic'] = $auto;
        $r['judge_average'] = $avg;
        $r['final'] = $auto + ($avg !== null ? (int) round($avg) : 0);
    }
    unset($r);

    usort($rows, static function (array $a, array $b): int {
        if ($a['final'] !== $b['final']) return $b['final'] <=> $a['final'];
        foreach (['avg_solution', 'avg_community', 'avg_creativity', 'avg_problem', 'avg_presentation'] as $k) {
            $av = (float) ($a[$k] ?? 0);
            $bv = (float) ($b[$k] ?? 0);
            if ($av !== $bv) return $bv <=> $av;
        }
        return strcasecmp((string) ($a['student_name'] ?? ''), (string) ($b['student_name'] ?? ''));
    });

    $rank = 0;
    foreach ($rows as $i => &$r) {
        $r['rank_position'] = $i + 1;
        $rank++;
    }
    unset($r);
    return $rows;
}

function new_school_student_performance_score(array $student): float
{
    $interviewCount = min(10, max(0, (int) ($student['interview_count'] ?? 0)));
    $score = $interviewCount * 6;

    if (($student['parent_consent_status'] ?? '') === 'approved') {
        $score += 12;
    }
    if (($student['school_approval_status'] ?? '') === 'approved') {
        $score += 12;
    }
    if (($student['teacher_approval_status'] ?? '') === 'approved') {
        $score += 12;
    }

    $submissionStatus = (string) ($student['submission_status'] ?? '');
    if ($submissionStatus === 'submitted') {
        $score += 14;
    } elseif ($submissionStatus === 'complete') {
        $score += 24;
    } elseif ($submissionStatus === 'winner') {
        $score += 34;
    }

    $submissionScore = (float) ($student['submission_score'] ?? 0);
    if ($submissionScore > 0) {
        $score += min(24, $submissionScore);
    }

    if ((int) ($student['has_submission'] ?? 0) > 0) {
        $score += 4;
    }

    return round($score, 2);
}

/**
 * Per-request cached bulk maps for the 215-model ranking (one query each, reused
 * across the many new_school_rank_students() calls in a single request — e.g.
 * new_school_rank_teachers() ranks each teacher's students). Guarded so a
 * pre-migration DB (missing columns/tables) degrades to 0 instead of erroring.
 */
function ns_verified_interview_map(): array
{
    static $m = null;
    if ($m !== null) {
        return $m;
    }
    $m = [];
    try {
        foreach (db()->query("SELECT student_id, COUNT(*) AS c FROM new_school_business_interviews WHERE signature IS NOT NULL AND signature <> '' GROUP BY student_id")->fetchAll() as $r) {
            $m[(int) $r['student_id']] = (int) $r['c'];
        }
    } catch (\Throwable $e) { /* signature column may not exist pre-migration */ }
    return $m;
}
function ns_material_type_map(): array
{
    static $m = null;
    if ($m !== null) {
        return $m;
    }
    $m = [];
    try {
        foreach (db()->query('SELECT student_id, COUNT(DISTINCT material_type) AS c FROM new_school_supporting_materials GROUP BY student_id')->fetchAll() as $r) {
            $m[(int) $r['student_id']] = (int) $r['c'];
        }
    } catch (\Throwable $e) { /* table may not exist pre-migration */ }
    return $m;
}
function ns_submission_flags_map(): array
{
    static $m = null;
    if ($m !== null) {
        return $m;
    }
    $m = [];
    try {
        foreach (db()->query('SELECT student_id, video_url, written_url, ai_note, ai_url, community_note, community_url FROM new_school_submissions')->fetchAll() as $r) {
            $m[(int) $r['student_id']] = $r;
        }
    } catch (\Throwable $e) {
        foreach (db()->query('SELECT student_id, video_url, written_url FROM new_school_submissions')->fetchAll() as $r) {
            $m[(int) $r['student_id']] = $r;
        }
    }
    return $m;
}
/** Bulk map student_id => average submitted judge score (for final-score ranking). */
function ns_student_judge_average_map(): array
{
    static $m = null;
    if ($m !== null) {
        return $m;
    }
    $m = [];
    try {
        $rows = db()->query(
            "SELECT sub.student_id, AVG(js.total) AS avg_total
             FROM new_school_submissions sub
             INNER JOIN new_school_judge_scores js ON js.submission_id = sub.id AND js.status = 'submitted'
             GROUP BY sub.student_id"
        )->fetchAll();
        foreach ($rows as $r) {
            $m[(int) $r['student_id']] = (float) $r['avg_total'];
        }
    } catch (\Throwable $e) { /* judge tables may not exist pre-migration */ }
    return $m;
}

function new_school_rank_students(array $students): array
{
    // Per-request cached bulk maps → the 215 total per student with no N+1 storm,
    // and no repeated full-table scans across the many rank calls in one request.
    $bonusMap = new_school_student_bonus_map();
    $vMap = ns_verified_interview_map();
    $mMap = ns_material_type_map();
    $sMap = ns_submission_flags_map();
    $jMap = ns_student_judge_average_map();

    $ranked = [];
    foreach ($students as $student) {
        if (!is_array($student)) {
            continue;
        }
        $sid = (int) ($student['id'] ?? 0);
        $student['performance_score'] = new_school_student_performance_score($student);
        $parts = new_school_automatic_parts($student, $vMap[$sid] ?? 0, $mMap[$sid] ?? 0, $sMap[$sid] ?? null);
        $student['automatic_points'] = new_school_automatic_breakdown($parts)['total'];
        // Automatic component = 215 automatic total + admin bonus.
        $student['student_points'] = $student['automatic_points'] + (int) ($bonusMap[$sid] ?? 0);
        // Judge component (average of submitted judge scores) + Final Competition Score.
        $avg = $jMap[$sid] ?? null;
        $student['judge_average'] = $avg !== null ? round($avg, 2) : null;
        $student['final_score'] = $student['student_points'] + ($avg !== null ? (int) round($avg) : 0);
        $ranked[] = $student;
    }

    usort($ranked, static function (array $left, array $right): int {
        // Primary: Final Competition Score (automatic + admin bonus + avg judge score).
        $leftFinal = (int) ($left['final_score'] ?? 0);
        $rightFinal = (int) ($right['final_score'] ?? 0);
        if ($leftFinal !== $rightFinal) {
            return $rightFinal <=> $leftFinal;
        }

        // Tie-break 1: automatic points (auto + admin bonus).
        $leftPoints = (int) ($left['student_points'] ?? 0);
        $rightPoints = (int) ($right['student_points'] ?? 0);
        if ($leftPoints !== $rightPoints) {
            return $rightPoints <=> $leftPoints;
        }

        $leftScore = (float) ($left['performance_score'] ?? 0);
        $rightScore = (float) ($right['performance_score'] ?? 0);
        if ($leftScore !== $rightScore) {
            return $rightScore <=> $leftScore;
        }

        $leftInterviews = (int) ($left['interview_count'] ?? 0);
        $rightInterviews = (int) ($right['interview_count'] ?? 0);
        if ($leftInterviews !== $rightInterviews) {
            return $rightInterviews <=> $leftInterviews;
        }

        $leftSubmitted = (int) ($left['has_submission'] ?? 0);
        $rightSubmitted = (int) ($right['has_submission'] ?? 0);
        if ($leftSubmitted !== $rightSubmitted) {
            return $rightSubmitted <=> $leftSubmitted;
        }

        $leftName = strtolower((string) ($left['full_name'] ?? ''));
        $rightName = strtolower((string) ($right['full_name'] ?? ''));
        return $leftName <=> $rightName;
    });

    foreach ($ranked as $index => &$student) {
        $student['rank_position'] = $index + 1;
    }
    unset($student);

    return $ranked;
}

function new_school_rank_teachers(array $teachers, array $students): array
{
    $teacherPointsMap = new_school_points_totals_map('teacher');
    $teacherGroups = [];
    foreach ($students as $student) {
        $teacherId = (int) ($student['teacher_id'] ?? 0);
        if ($teacherId <= 0) {
            continue;
        }
        $teacherGroups[$teacherId][] = $student;
    }

    $ranked = [];
    foreach ($teachers as $teacher) {
        if (!is_array($teacher)) {
            continue;
        }

        $teacherStudents = $teacherGroups[(int) $teacher['id']] ?? [];
        $rankedStudents = new_school_rank_students($teacherStudents);
        $topStudent = $rankedStudents[0] ?? null;
        $totalScore = 0.0;
        foreach ($rankedStudents as $student) {
            $totalScore += (float) ($student['performance_score'] ?? 0);
        }

        $teacher['students_total'] = count($teacherStudents);
        $teacher['teacher_points'] = (int) ($teacherPointsMap[(int) ($teacher['id'] ?? 0)] ?? 0);
        $teacher['ranking_score'] = round($totalScore, 2);
        $teacher['average_student_score'] = $teacherStudents !== [] ? round($totalScore / count($teacherStudents), 2) : 0;
        $teacher['top_student_name'] = $topStudent['full_name'] ?? null;
        $teacher['top_student_participant_id'] = $topStudent['participant_id'] ?? null;
        $teacher['top_student_score'] = $topStudent['performance_score'] ?? null;
        $teacher['top_student_rank'] = $topStudent['rank_position'] ?? null;
        $ranked[] = $teacher;
    }

    usort($ranked, static function (array $left, array $right): int {
        // Primary: teacher total points (auto +2 per student submission + admin bonus).
        $leftPoints = (int) ($left['teacher_points'] ?? 0);
        $rightPoints = (int) ($right['teacher_points'] ?? 0);
        if ($leftPoints !== $rightPoints) {
            return $rightPoints <=> $leftPoints;
        }

        $leftScore = (float) ($left['ranking_score'] ?? 0);
        $rightScore = (float) ($right['ranking_score'] ?? 0);
        if ($leftScore !== $rightScore) {
            return $rightScore <=> $leftScore;
        }

        $leftStudents = (int) ($left['students_total'] ?? 0);
        $rightStudents = (int) ($right['students_total'] ?? 0);
        if ($leftStudents !== $rightStudents) {
            return $rightStudents <=> $leftStudents;
        }

        $leftTop = (float) ($left['top_student_score'] ?? 0);
        $rightTop = (float) ($right['top_student_score'] ?? 0);
        if ($leftTop !== $rightTop) {
            return $rightTop <=> $leftTop;
        }

        $leftName = strtolower((string) ($left['teacher_full_name'] ?? ''));
        $rightName = strtolower((string) ($right['teacher_full_name'] ?? ''));
        return $leftName <=> $rightName;
    });

    foreach ($ranked as $index => &$teacher) {
        $teacher['rank_position'] = $index + 1;
    }
    unset($teacher);

    return $ranked;
}

function new_school_find_student_rank_position(array $students, int $studentId): ?int
{
    foreach ($students as $student) {
        if ((int) ($student['id'] ?? 0) === $studentId) {
            return (int) ($student['rank_position'] ?? 0) ?: null;
        }
    }

    return null;
}

function new_school_submission_is_locked(array $student, int $interviewCount): bool
{
    // Teacher approval is the only gate for a student (parent + school gates removed).
    return !(
        ($student['teacher_approval_status'] ?? '') === 'approved'
        && $interviewCount >= 10
    );
}

function new_school_overall_status(array $student, int $interviewCount): string
{
    if (($student['submission_status'] ?? '') === 'complete') {
        return 'submission_complete';
    }
    if (($student['submission_status'] ?? '') === 'submitted') {
        return 'submission_submitted';
    }
    // Teacher approval is the only participation gate for a student.
    if (($student['teacher_approval_status'] ?? '') !== 'approved') {
        return 'teacher_approval_pending';
    }
    if ($interviewCount < 10) {
        return 'interviews_pending';
    }
    return 'eligible_to_submit';
}

function new_school_status_tracker(array $student, int $interviewCount): array
{
    return [
        ['label' => 'Student Registered', 'complete' => true],
        ['label' => 'Teacher Approval', 'complete' => ($student['teacher_approval_status'] ?? '') === 'approved'],
        ['label' => '10 Business Interviews', 'complete' => $interviewCount >= 10],
        ['label' => 'Eligible To Submit', 'complete' => $interviewCount >= 10
            && ($student['teacher_approval_status'] ?? '') === 'approved'],
        ['label' => 'Final Submission', 'complete' => in_array((string) ($student['submission_status'] ?? ''), ['submitted', 'complete', 'winner'], true)],
    ];
}

function new_school_fetch_student_by_user_id(int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.user_id = ?
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $student = $stmt->fetch();
    return $student ?: null;
}

function new_school_fetch_student_by_token(string $token): ?array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.qr_token = ?
         LIMIT 1'
    );
    $stmt->execute([$token]);
    $student = $stmt->fetch();
    return $student ?: null;
}

function new_school_fetch_student_by_id(int $studentId): ?array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.id = ?
         LIMIT 1'
    );
    $stmt->execute([$studentId]);
    $student = $stmt->fetch();
    return $student ?: null;
}

function new_school_fetch_student_by_participant_id(string $participantId): ?array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.participant_id = ?
         LIMIT 1'
    );
    $stmt->execute([$participantId]);
    $student = $stmt->fetch();
    return $student ?: null;
}

function new_school_fetch_school_by_user_id(int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM new_school_schools WHERE user_id = ? LIMIT 1'
    );
    $stmt->execute([$userId]);
    $school = $stmt->fetch();
    return $school ?: null;
}

function new_school_fetch_school_by_id(int $schoolId): ?array
{
    $stmt = db()->prepare('SELECT * FROM new_school_schools WHERE id = ? LIMIT 1');
    $stmt->execute([$schoolId]);
    $school = $stmt->fetch();
    return $school ?: null;
}

function new_school_fetch_school_by_name(string $schoolName): ?array
{
    $stmt = db()->prepare('SELECT * FROM new_school_schools WHERE school_name = ? LIMIT 1');
    $stmt->execute([$schoolName]);
    $school = $stmt->fetch();
    return $school ?: null;
}

/**
 * TrendCatch EDU intake: find a school by name, or create an unclaimed EDU-managed
 * school (no principal yet, status 'registered' so it stays out of the public dropdown
 * until an admin makes it live). Lets a teacher/student register before their school is
 * formally registered/approved. Returns the school row, or null if the name is blank.
 */
function new_school_find_or_create_edu_school(string $name, string $email = '', string $website = ''): ?array
{
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $existing = new_school_fetch_school_by_name($name);
    if ($existing) {
        return $existing;
    }
    $pdo = db();
    $stmt = $pdo->prepare(
        'INSERT INTO new_school_schools
            (user_id, school_name, school_address, school_district, main_phone,
             principal_name, administrator_name, administrator_email, administrator_phone,
             school_website, status, origin, claim_status)
         VALUES (NULL, ?, "", "", "", "", "", ?, "", ?, "registered", "trendcatch_edu", "unclaimed")'
    );
    $stmt->execute([$name, trim($email), trim($website)]);
    return new_school_fetch_school_by_id((int) $pdo->lastInsertId());
}

/** Total people (students + teachers + parents) linked to a school — the EDU counter. */
function new_school_school_user_count(int $schoolId): int
{
    $stmt = db()->prepare(
        'SELECT
            (SELECT COUNT(*) FROM new_school_students s WHERE s.school_id = ?)
          + (SELECT COUNT(*) FROM new_school_teachers t WHERE t.school_id = ?)
          + (SELECT COUNT(*) FROM new_school_parents p
               INNER JOIN new_school_students ps ON ps.id = p.student_id
               WHERE ps.school_id = ?) AS total'
    );
    $stmt->execute([$schoolId, $schoolId, $schoolId]);
    return (int) $stmt->fetchColumn();
}

function new_school_fetch_teacher_by_user_id(int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT t.*, s.school_name AS linked_school_name
         FROM new_school_teachers t
         INNER JOIN new_school_schools s ON s.id = t.school_id
         WHERE t.user_id = ?
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $teacher = $stmt->fetch();
    return $teacher ?: null;
}

function new_school_fetch_teacher_by_id(int $teacherId): ?array
{
    $stmt = db()->prepare(
        'SELECT t.*, s.school_name AS linked_school_name
         FROM new_school_teachers t
         INNER JOIN new_school_schools s ON s.id = t.school_id
         WHERE t.id = ?
         LIMIT 1'
    );
    $stmt->execute([$teacherId]);
    $teacher = $stmt->fetch();
    return $teacher ?: null;
}

function new_school_fetch_parent_by_student_id(int $studentId): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM new_school_parents WHERE student_id = ? LIMIT 1'
    );
    $stmt->execute([$studentId]);
    $parent = $stmt->fetch();
    return $parent ?: null;
}

function new_school_fetch_parent_by_user_id(int $userId): ?array
{
    $stmt = db()->prepare(
        'SELECT p.*, s.full_name AS student_full_name, s.school_name AS student_school_name, s.participant_id
         FROM new_school_parents p
         INNER JOIN new_school_students s ON s.id = p.student_id
         WHERE p.user_id = ?
         LIMIT 1'
    );
    $stmt->execute([$userId]);
    $parent = $stmt->fetch();
    return $parent ?: null;
}

function new_school_student_interview_count(int $studentId): int
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM new_school_business_interviews WHERE student_id = ?');
    $stmt->execute([$studentId]);
    return (int) $stmt->fetchColumn();
}

function new_school_fetch_student_interviews(int $studentId): array
{
    $stmt = db()->prepare(
        'SELECT *
         FROM new_school_business_interviews
         WHERE student_id = ?
         ORDER BY visit_number ASC, created_at ASC'
    );
    $stmt->execute([$studentId]);
    return $stmt->fetchAll();
}

function new_school_fetch_student_approvals(int $studentId): array
{
    $stmt = db()->prepare(
        'SELECT *
         FROM new_school_approvals
         WHERE student_id = ?
         ORDER BY approval_type ASC'
    );
    $stmt->execute([$studentId]);
    $rows = $stmt->fetchAll();
    $map = ['school' => null, 'teacher' => null];
    foreach ($rows as $row) {
        $map[(string) $row['approval_type']] = $row;
    }
    return $map;
}

function new_school_placeholder_list(int $count): string
{
    return implode(',', array_fill(0, max(1, $count), '?'));
}

function new_school_fetch_businesses_by_student_ids(array $studentIds): array
{
    $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0));
    if ($studentIds === []) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT bi.*, s.full_name AS student_name, s.participant_id, s.grade_level, s.school_name, u.email AS student_email
         FROM new_school_business_interviews bi
         INNER JOIN new_school_students s ON s.id = bi.student_id
         INNER JOIN users u ON u.id = s.user_id
         WHERE bi.student_id IN (' . new_school_placeholder_list(count($studentIds)) . ')
         ORDER BY bi.student_id ASC, bi.visit_number ASC, bi.created_at ASC'
    );
    $stmt->execute($studentIds);
    return $stmt->fetchAll();
}

function new_school_fetch_submissions_by_student_ids(array $studentIds): array
{
    $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0));
    if ($studentIds === []) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT sub.*, s.full_name AS student_name, s.participant_id, s.grade_level, s.school_name, u.email AS student_email,
                b.business_name AS source_business_name, b.owner_name AS source_owner_name, b.business_category AS source_business_category,
                rv.full_name AS reviewer_name, rv.email AS reviewer_email
         FROM new_school_submissions sub
         INNER JOIN new_school_students s ON s.id = sub.student_id
         INNER JOIN users u ON u.id = s.user_id
         LEFT JOIN new_school_business_interviews b ON b.id = sub.source_business_id
         LEFT JOIN users rv ON rv.id = sub.reviewed_by_user_id
         WHERE sub.student_id IN (' . new_school_placeholder_list(count($studentIds)) . ')
         ORDER BY COALESCE(sub.reviewed_at, sub.submission_date, sub.updated_at) DESC, sub.created_at DESC'
    );
    $stmt->execute($studentIds);
    return $stmt->fetchAll();
}

function new_school_fetch_approvals_by_student_ids(array $studentIds): array
{
    $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0));
    if ($studentIds === []) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT a.*, s.full_name AS student_name, s.participant_id, s.grade_level, s.school_name, u.email AS student_email
         FROM new_school_approvals a
         INNER JOIN new_school_students s ON s.id = a.student_id
         INNER JOIN users u ON u.id = s.user_id
         WHERE a.student_id IN (' . new_school_placeholder_list(count($studentIds)) . ')
         ORDER BY a.updated_at DESC, a.created_at DESC'
    );
    $stmt->execute($studentIds);
    return $stmt->fetchAll();
}

function new_school_fetch_parents_by_student_ids(array $studentIds): array
{
    $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0));
    if ($studentIds === []) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT p.*, s.full_name AS student_name, s.participant_id, s.school_name, s.grade_level, s.parent_consent_status,
                u.email AS student_email
         FROM new_school_parents p
         INNER JOIN new_school_students s ON s.id = p.student_id
         INNER JOIN users u ON u.id = s.user_id
         WHERE p.student_id IN (' . new_school_placeholder_list(count($studentIds)) . ')
         ORDER BY p.updated_at DESC, p.created_at DESC'
    );
    $stmt->execute($studentIds);
    return $stmt->fetchAll();
}

function new_school_fetch_winners_by_student_ids(array $studentIds): array
{
    $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0));
    if ($studentIds === []) {
        return [];
    }

    $stmt = db()->prepare(
        'SELECT w.*, s.full_name AS student_name, s.participant_id, s.grade_level, s.school_name, u.email AS student_email,
                sub.score, sub.rank_position, sub.status AS submission_status
         FROM new_school_winners w
         INNER JOIN new_school_students s ON s.id = w.student_id
         INNER JOIN users u ON u.id = s.user_id
         INNER JOIN new_school_submissions sub ON sub.id = w.submission_id
         WHERE w.student_id IN (' . new_school_placeholder_list(count($studentIds)) . ')
         ORDER BY w.created_at DESC'
    );
    $stmt->execute($studentIds);
    return $stmt->fetchAll();
}

/* ============================================================================
 * Role-based data redaction (privacy / data isolation).
 *
 * Teacher and school must NOT see student submission/interview CONTENT, and the
 * teacher must not see student PII. Only admin sees everything. These helpers are
 * a default-deny whitelist: any role that is not explicitly 'admin' (including an
 * unknown/empty kind) gets the most restricted view, so a future column can never
 * silently leak. Always redact at the call site, never inside the fetch/builder.
 * ==========================================================================*/

// Interview metadata visible to teacher + school (content fields are dropped).
const NS_INTERVIEW_SAFE_KEYS = [
    'id', 'student_id', 'visit_number', 'business_name', 'business_category',
    'date_of_visit', 'created_at', 'updated_at',
    'student_name', 'participant_id', 'grade_level', 'school_name',
];

// Submission status/score visible to teacher + school (project content is dropped).
const NS_SUBMISSION_SAFE_KEYS = [
    'id', 'student_id', 'status', 'score', 'rank_position', 'submission_date',
    'reviewed_at', 'created_at', 'updated_at',
    'source_business_name', 'source_business_category', 'reviewer_name',
    'student_name', 'participant_id', 'grade_level', 'school_name',
];

// Student fields visible to TEACHER only (PII dropped). School keeps the full roster row.
const NS_STUDENT_SAFE_KEYS = [
    'id', 'full_name', 'participant_id', 'grade_level', 'school_id', 'teacher_id',
    'school_name', 'teacher_full_name', 'teacher_status', 'school_status', 'avatar_url',
    'parent_consent_status', 'school_approval_status', 'teacher_approval_status',
    'submission_status', 'overall_status',
    'interview_count', 'has_submission', 'submission_score', 'submission_rank_position',
    'performance_score', 'student_points', 'automatic_points', 'judge_average', 'final_score', 'rank_position', 'created_at', 'updated_at',
];

// Approval workflow fields visible to teacher (student_email / reviewer_email / notes / signature dropped).
const NS_APPROVAL_SAFE_KEYS = [
    'id', 'student_id', 'approval_type', 'status', 'reviewer_name', 'reviewer_role',
    'approved_at', 'recorded_at', 'created_at', 'updated_at',
    'student_name', 'participant_id', 'grade_level', 'school_name',
];

// Parent-link fields visible to the teacher who runs the Parent Approvals tab. The
// parent's contact details, home address and digital signature are NEVER exposed —
// the teacher only needs the name, relationship and link status to approve.
const NS_PARENT_SAFE_KEYS = [
    'id', 'student_id', 'link_status', 'student_confirmed_at', 'approved_at',
    'created_at', 'updated_at', 'parent_full_name', 'relationship_to_student',
    'student_name', 'participant_id', 'grade_level', 'school_name', 'parent_consent_status',
];

function new_school_pick(array $row, array $allow): array
{
    return array_intersect_key($row, array_flip($allow));
}

function new_school_redact_rows(array $rows, array $allow): array
{
    return array_map(
        static fn($row) => is_array($row) ? new_school_pick($row, $allow) : $row,
        $rows
    );
}

/**
 * Redact an assembled teacher/school dashboard payload in place of role.
 * admin -> untouched; school -> hide interview+submission content (keep roster);
 * teacher/default -> also strip student PII + parent + approval emails.
 */
function new_school_redact_dashboard(array $payload, array $scope): array
{
    $kind = $scope['kind'] ?? '';
    if ($kind === 'admin') {
        return $payload;
    }

    if (isset($payload['businesses'])) {
        $payload['businesses'] = new_school_redact_rows($payload['businesses'], NS_INTERVIEW_SAFE_KEYS);
    }
    if (isset($payload['submissions'])) {
        $payload['submissions'] = new_school_redact_rows($payload['submissions'], NS_SUBMISSION_SAFE_KEYS);
    }
    // Parent rows (teacher Parent Approvals tab) carry contact details + a digital
    // signature — strip everything except the link-approval essentials.
    if (isset($payload['parents'])) {
        $payload['parents'] = new_school_redact_rows($payload['parents'], NS_PARENT_SAFE_KEYS);
    }

    if ($kind !== 'school') {
        // teacher + default (most restricted): strip student PII everywhere it appears.
        if (isset($payload['students'])) {
            $payload['students'] = new_school_redact_rows($payload['students'], NS_STUDENT_SAFE_KEYS);
        }
        if (isset($payload['rankings']['students'])) {
            $payload['rankings']['students'] = new_school_redact_rows($payload['rankings']['students'], NS_STUDENT_SAFE_KEYS);
        }
        if (isset($payload['approvals'])) {
            $payload['approvals'] = new_school_redact_rows($payload['approvals'], NS_APPROVAL_SAFE_KEYS);
        }
        if (isset($payload['winners'])) {
            $payload['winners'] = array_map(
                static fn($w) => is_array($w) ? array_diff_key($w, array_flip(['student_email', 'reviewer_email'])) : $w,
                $payload['winners']
            );
        }
        unset($payload['parent']);
    }

    return $payload;
}

/**
 * Redact a single-student context (from new_school_build_student_context) by role.
 * Used by GET new-school/businesses?student_id=X for teacher/school drill-downs.
 */
function new_school_redact_student_context(array $ctx, array $scope): array
{
    $kind = $scope['kind'] ?? '';
    if ($kind === 'admin') {
        return $ctx;
    }

    if (isset($ctx['interviews'])) {
        $ctx['interviews'] = new_school_redact_rows($ctx['interviews'], NS_INTERVIEW_SAFE_KEYS);
    }
    if (isset($ctx['submission']) && is_array($ctx['submission'])) {
        $ctx['submission'] = new_school_pick($ctx['submission'], NS_SUBMISSION_SAFE_KEYS);
    }

    if ($kind !== 'school') {
        if (isset($ctx['student']) && is_array($ctx['student'])) {
            $ctx['student'] = new_school_pick($ctx['student'], NS_STUDENT_SAFE_KEYS);
        }
        if (isset($ctx['approvals'])) {
            $ctx['approvals'] = new_school_redact_rows($ctx['approvals'], NS_APPROVAL_SAFE_KEYS);
        }
        // Nested ranking leaderboards embed full rows of OTHER students - strip their PII too.
        foreach (['school', 'teacher'] as $rk) {
            if (isset($ctx['rankings'][$rk]['leaderboard'])) {
                $ctx['rankings'][$rk]['leaderboard'] = new_school_redact_rows($ctx['rankings'][$rk]['leaderboard'], NS_STUDENT_SAFE_KEYS);
            }
        }
        $ctx['parent'] = null;
    }

    return $ctx;
}

function new_school_fetch_notifications_for_scope(array $studentIds, array $roles, int $limit = 12): array
{
    $studentIds = array_values(array_filter(array_map('intval', $studentIds), static fn(int $id): bool => $id > 0));
    $roles = array_values(array_filter(array_map('strval', $roles), static fn(string $role): bool => $role !== ''));

    if ($studentIds === [] && $roles === []) {
        return [];
    }

    $clauses = [];
    $params = [];

    if ($studentIds !== []) {
        $clauses[] = 'n.student_id IN (' . new_school_placeholder_list(count($studentIds)) . ')';
        $params = array_merge($params, $studentIds);
    }

    if ($roles !== []) {
        $clauses[] = 'n.recipient_role IN (' . new_school_placeholder_list(count($roles)) . ')';
        $params = array_merge($params, $roles);
    }

    $clauses[] = "n.recipient_role = 'all'";

    $stmt = db()->prepare(
        'SELECT n.*, s.full_name AS student_name, s.participant_id, s.school_name
         FROM new_school_notifications n
         LEFT JOIN new_school_students s ON s.id = n.student_id
         WHERE ' . implode(' OR ', $clauses) . '
         ORDER BY n.created_at DESC
         LIMIT ' . max(1, $limit)
    );
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $payload = $row['payload_json'] ?? null;
        if (is_string($payload) && $payload !== '') {
            $decoded = json_decode($payload, true);
            $row['payload'] = is_array($decoded) ? $decoded : null;
        } else {
            $row['payload'] = null;
        }
    }
    unset($row);

    return $rows;
}

/* ==================== Auto-translation proxy (LibreTranslate + cache) ==================== */

function translation_cache_ensure(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS translation_cache (
            src_hash CHAR(40) NOT NULL,
            target VARCHAR(8) NOT NULL,
            translated MEDIUMTEXT NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (src_hash, target)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) { if (app_debug()) error_log('translation_cache_ensure: ' . $e->getMessage()); }
    $ready = true;
}

/**
 * Translate an array of English strings to $target via LibreTranslate, cached in
 * translation_cache. Fails OPEN — any string that can't be translated is returned
 * unchanged (so the UI just stays English rather than breaking). Configure the
 * endpoint with LIBRETRANSLATE_URL (+ optional LIBRETRANSLATE_API_KEY) in .env.
 */
function translate_texts(array $texts, string $target): array
{
    $target = preg_replace('/[^a-z]/', '', strtolower($target));
    if ($target === '' || $target === 'en') return $texts; // source language
    translation_cache_ensure();
    $pdo = db();
    $out = $texts;
    $hash = [];
    foreach ($texts as $i => $tx) { $hash[$i] = sha1($target . '|' . (string) $tx); }

    // 1) serve from cache
    $uniq = array_values(array_unique($hash));
    $cache = [];
    if ($uniq) {
        try {
            $in = implode(',', array_fill(0, count($uniq), '?'));
            $st = $pdo->prepare("SELECT src_hash, translated FROM translation_cache WHERE target = ? AND src_hash IN ($in)");
            $st->execute(array_merge([$target], $uniq));
            foreach ($st->fetchAll() as $r) { $cache[$r['src_hash']] = $r['translated']; }
        } catch (Throwable $e) { if (app_debug()) error_log('translate cache read: ' . $e->getMessage()); }
    }
    $need = [];
    foreach ($texts as $i => $tx) {
        if (isset($cache[$hash[$i]])) { $out[$i] = $cache[$hash[$i]]; } else { $need[$i] = (string) $tx; }
    }
    if (!$need) return $out;

    // 2) translate the misses. Prefer LibreTranslate if configured; otherwise fall
    //    back to MyMemory (free, keyless, zero-setup).
    $ins = $pdo->prepare('INSERT IGNORE INTO translation_cache (src_hash, target, translated) VALUES (?,?,?)');
    $save = function (int $origIndex, string $t) use (&$out, $ins, $hash, $target) {
        $out[$origIndex] = $t;
        try { $ins->execute([$hash[$origIndex], $target, $t]); } catch (Throwable $e) { /* ignore */ }
    };
    $pending = $need; // index => english text, whittled down as providers succeed
    $url = (string) env('LIBRETRANSLATE_URL', '');

    // Provider 1: LibreTranslate (batched, unlimited) if configured + reachable.
    if ($url !== '' && $pending) {
        try {
            $idx = array_keys($pending); $vals = array_values($pending);
            $payload = ['q' => $vals, 'source' => 'en', 'target' => $target, 'format' => 'text'];
            $apiKey = (string) env('LIBRETRANSLATE_API_KEY', '');
            if ($apiKey !== '') $payload['api_key'] = $apiKey;
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
            if ($resp !== false && $code < 400) {
                $tr = json_decode((string) $resp, true)['translatedText'] ?? null;
                if (is_array($tr)) {
                    foreach ($idx as $k => $origIndex) {
                        $t = (string) ($tr[$k] ?? '');
                        if ($t !== '') { $save($origIndex, $t); unset($pending[$origIndex]); }
                    }
                }
            }
        } catch (Throwable $e) { if (app_debug()) error_log('translate LibreTranslate: ' . $e->getMessage()); }
    }

    // Provider 2 (fallback / default): MyMemory — free & keyless, one cached GET
    // per phrase. Runs for anything LibreTranslate didn't cover (or if it's off).
    // Requests are run in PARALLEL (curl_multi, ~10 at a time) so a first-time
    // page translates in a fraction of the sequential time.
    if ($pending) {
        $email = (string) env('MYMEMORY_EMAIL', '');
        $entries = array_map(static fn($k, $v) => [$k, (string) $v], array_keys($pending), array_values($pending));
        $CONCURRENCY = 12;
        foreach (array_chunk($entries, $CONCURRENCY) as $group) {
            try {
                $mh = curl_multi_init();
                $handles = [];
                foreach ($group as [$origIndex, $tx]) {
                    $q = mb_substr($tx, 0, 500);
                    $u = 'https://api.mymemory.translated.net/get?q=' . rawurlencode($q) . '&langpair=' . rawurlencode('en|' . $target) . ($email !== '' ? '&de=' . rawurlencode($email) : '');
                    $ch = curl_init($u);
                    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
                    curl_multi_add_handle($mh, $ch);
                    $handles[(int) $origIndex] = $ch;
                }
                do { $status = curl_multi_exec($mh, $active); if ($active) curl_multi_select($mh, 1.0); } while ($active && $status === CURLM_OK);
                foreach ($handles as $origIndex => $ch) {
                    $resp = curl_multi_getcontent($ch);
                    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    if ($resp !== false && $resp !== null && $code < 400) {
                        $t = json_decode((string) $resp, true)['responseData']['translatedText'] ?? '';
                        if (is_string($t) && $t !== '') $save($origIndex, $t);
                    }
                    curl_multi_remove_handle($mh, $ch); curl_close($ch);
                }
                curl_multi_close($mh);
            } catch (Throwable $e) { if (app_debug()) error_log('translate MyMemory multi: ' . $e->getMessage()); }
        }
    }
    return $out;
}

/** Resolve which notification rows a user may see: ['admin'=>true] OR ['ids'=>[], 'roles'=>[]]. */
function notifications_scope_for_user(array $user): array
{
    $role = (string) ($user['role'] ?? '');
    $uid = (int) ($user['id'] ?? 0);
    if (in_array($role, ['admin', 'super_admin', 'editor'], true)) return ['admin' => true];
    if ($role === 'student') { $s = new_school_fetch_student_by_user_id($uid); return ['ids' => $s ? [(int) $s['id']] : [], 'roles' => ['student']]; }
    if ($role === 'parent') { $p = new_school_fetch_parent_by_user_id($uid); return ['ids' => $p ? [(int) $p['student_id']] : [], 'roles' => ['parent']]; }
    if ($role === 'teacher') {
        $t = new_school_fetch_teacher_by_user_id($uid); $ids = [];
        if ($t) foreach (new_school_fetch_students_for_teacher($t) as $r) { $ids[] = (int) $r['id']; }
        return ['ids' => $ids, 'roles' => ['teacher']];
    }
    if ($role === 'school') {
        $sc = new_school_fetch_school_by_user_id($uid); $ids = [];
        if ($sc) foreach (new_school_fetch_students_for_school($sc) as $r) { $ids[] = (int) $r['id']; }
        return ['ids' => $ids, 'roles' => ['school']];
    }
    // judge/business/fellow: role-broadcast + per-user targeted rows (recipient_user_id).
    if (in_array($role, ['judge', 'business', 'fellow'], true)) return ['ids' => [], 'roles' => [$role]];
    return ['ids' => [], 'roles' => []]; // others: only per-user (recipient_user_id) + 'all'
}

/** Build the WHERE clause + params matching every row this user should see.
 *  Precise scoping so notifications never leak across users of the same role:
 *   - a row aimed at a specific user matches only via recipient_user_id
 *   - student/parent/teacher/school role rows match only for THEIR student(s)
 *   - judge/business/fellow role rows match only when NOT aimed at a specific user
 *   - recipient_role='all' is a true global broadcast. */
function notifications_where_for_user(array $user): array
{
    $uid = (int) ($user['id'] ?? 0);
    $role = (string) ($user['role'] ?? '');
    if (in_array($role, ['admin', 'super_admin', 'editor'], true)) return ['1=1', []];

    $scope = notifications_scope_for_user($user);
    $ids = array_values(array_filter(array_map('intval', $scope['ids'] ?? []), static fn(int $i): bool => $i > 0));

    // Always: rows targeted at THIS user, plus true global broadcasts.
    $clauses = ['recipient_user_id = ?', "recipient_role = 'all'"];
    $params = [$uid];

    if (in_array($role, ['student', 'parent', 'teacher', 'school'], true)) {
        // Role rows are scoped to the student(s) this user is responsible for —
        // never every row of the role (that leaked across users).
        if ($ids) {
            $clauses[] = '(recipient_role = ? AND student_id IN (' . new_school_placeholder_list(count($ids)) . '))';
            $params[] = $role;
            $params = array_merge($params, $ids);
        }
    } elseif (in_array($role, ['judge', 'business', 'fellow'], true)) {
        // Role broadcasts that are NOT aimed at one specific user.
        $clauses[] = '(recipient_role = ? AND recipient_user_id IS NULL)';
        $params[] = $role;
    }
    return ['(' . implode(' OR ', $clauses) . ')', $params];
}

/** Where a notification should take the viewer when clicked — the viewer's own
 *  dashboard, plus a best-effort tab hint by notification type. */
function notifications_link_for(string $type, string $role): string
{
    $base = [
        'student' => '/new-school', 'parent' => '/new-school', 'teacher' => '/new-school', 'school' => '/new-school',
        'judge' => '/judge', 'business' => '/business', 'fellow' => '/fellow',
        'sponsor' => '/sponsor', 'partner' => '/partner-portal', 'media' => '/media-portal', 'volunteer' => '/volunteer',
    ][$role] ?? '/dashboard';
    $isNs = in_array($role, ['student', 'parent', 'teacher', 'school'], true);
    $isEco = in_array($role, ['sponsor', 'partner', 'media', 'volunteer'], true);

    if ($type === 'event_featured') return '/events';
    if ($type === 'partner_logo_review') return '/admin?tab=ecosystem';
    if ($type === 'partner_listed') return $base;
    if ($type === 'partner_logo_rejected') return $base . '#branding';
    if ($type === 'chat') {
        if ($isNs) return $base . '?tab=chat';
        if ($role === 'business' || $isEco) return $base . '#messages';
        if ($role === 'member') return '/dashboard#messages';
        return $base;
    }
    if (in_array($type, ['job_offer', 'job_offer_consent', 'job_offer_info', 'offer_confirmed'], true)) {
        if ($role === 'student') return $base . '?tab=jobs';
        if ($role === 'parent') return $base . '?tab=overview';
        if ($role === 'business') return $base . '#pipeline';
        if ($role === 'sponsor') return $base . '#applications';
        return $base;
    }
    if ($type === 'advanced') return $isNs ? $base . '?tab=overview' : $base;
    if ($type === 'submissions_released') return $role === 'judge' ? '/judge' : $base;
    if (in_array($type, ['approval', 'approval_needed', 'link_request'], true)) return $isNs ? $base . '?tab=approvals' : $base;
    return $base;
}

/** Unified notifications feed for the signed-in user: {items, unread}. */
function notifications_feed_for_user(array $user, int $limit = 20): array
{
    new_school_workflow_ensure_schema();
    $role = (string) ($user['role'] ?? '');
    [$where, $params] = notifications_where_for_user($user);
    $stmt = db()->prepare('SELECT id, notification_type, title, message, payload_json, is_read, created_at FROM new_school_notifications WHERE ' . $where . ' ORDER BY created_at DESC LIMIT ' . max(1, $limit));
    $stmt->execute($params);
    $items = array_map(static function (array $r) use ($role): array {
        $type = (string) ($r['notification_type'] ?? '');
        $payload = !empty($r['payload_json']) ? (json_decode((string) $r['payload_json'], true) ?: []) : [];
        return [
            'id'         => (int) $r['id'],
            'type'       => $type,
            'title'      => (string) ($r['title'] ?? ''),
            'message'    => (string) ($r['message'] ?? ''),
            'payload'    => $payload,
            'link'       => notifications_link_for($type, $role),
            'is_read'    => (int) ($r['is_read'] ?? 0) === 1,
            'created_ts' => isset($r['created_at']) ? strtotime((string) $r['created_at']) : 0,
        ];
    }, $stmt->fetchAll());
    return ['items' => $items, 'unread' => count(array_filter($items, static fn(array $i): bool => !$i['is_read']))];
}

/** Mark all of the user's own notifications read. */
function notifications_mark_all_read(array $user): void
{
    new_school_workflow_ensure_schema();
    [$where, $params] = notifications_where_for_user($user);
    db()->prepare('UPDATE new_school_notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE is_read = 0 AND ' . $where)->execute($params);
}

function new_school_add_notification(?int $studentId, string $recipientRole, string $type, string $title, string $message, array $payload = [], ?int $recipientUserId = null): void
{
    $stmt = db()->prepare(
        'INSERT INTO new_school_notifications (
            student_id, recipient_role, recipient_user_id, notification_type, title, message, payload_json
         ) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $studentId,
        $recipientRole,
        $recipientUserId,
        $type,
        $title,
        $message,
        $payload !== [] ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
    ]);
}

function new_school_fetch_notification_by_id(int $notificationId): ?array
{
    $stmt = db()->prepare(
        'SELECT n.*, s.full_name AS student_name, s.participant_id, s.school_name
         FROM new_school_notifications n
         LEFT JOIN new_school_students s ON s.id = n.student_id
         WHERE n.id = ?
         LIMIT 1'
    );
    $stmt->execute([$notificationId]);
    $notification = $stmt->fetch();
    return $notification ?: null;
}

function new_school_notification_can_access(array $user, array $notification): bool
{
    if (in_array((string) ($user['role'] ?? ''), ['admin', 'super_admin', 'editor'], true)) {
        return true;
    }

    $recipientRole = (string) ($notification['recipient_role'] ?? '');
    if (!in_array($recipientRole, ['student', 'parent', 'school', 'teacher', 'all'], true)) {
        return false;
    }

    $studentId = (int) ($notification['student_id'] ?? 0);
    if ($studentId <= 0) {
        return false;
    }

    $role = (string) ($user['role'] ?? '');
    if ($role === 'student') {
        if (!in_array($recipientRole, ['student', 'all'], true)) {
            return false;
        }
        $student = new_school_fetch_student_by_user_id((int) $user['id']);
        return $student && (int) $student['id'] === $studentId;
    }

    if ($role === 'parent') {
        if (!in_array($recipientRole, ['parent', 'all'], true)) {
            return false;
        }
        $parent = new_school_fetch_parent_by_user_id((int) $user['id']);
        return $parent && (int) $parent['student_id'] === $studentId;
    }

    if ($role === 'school') {
        if (!in_array($recipientRole, ['school', 'all'], true)) {
            return false;
        }
        $school = new_school_fetch_school_by_user_id((int) $user['id']);
        if (!$school) {
            return false;
        }
        $student = new_school_fetch_student_by_id($studentId);
        return $student && (
            (int) ($student['school_id'] ?? 0) === (int) $school['id']
            || (string) ($student['school_name'] ?? '') === (string) ($school['school_name'] ?? '')
        );
    }

    if ($role === 'teacher') {
        if (!in_array($recipientRole, ['teacher', 'all'], true)) {
            return false;
        }
        $teacher = new_school_fetch_teacher_by_user_id((int) $user['id']);
        if (!$teacher) {
            return false;
        }
        $student = new_school_fetch_student_by_id($studentId);
        return $student && (
            (int) ($student['teacher_id'] ?? 0) === (int) $teacher['id']
            || (int) ($student['school_id'] ?? 0) === (int) $teacher['school_id']
            || (string) ($student['school_name'] ?? '') === (string) ($teacher['linked_school_name'] ?? '')
        );
    }

    return false;
}

function new_school_fetch_submission_by_student_id(int $studentId): ?array
{
    $stmt = db()->prepare(
        'SELECT s.*, b.business_name AS source_business_name, b.owner_name AS source_owner_name, b.business_address AS source_business_address,
                b.business_phone AS source_business_phone, b.date_of_visit AS source_date_of_visit, b.business_category AS source_business_category,
                rv.full_name AS reviewer_name, rv.email AS reviewer_email
         FROM new_school_submissions s
         LEFT JOIN new_school_business_interviews b ON b.id = s.source_business_id
         LEFT JOIN users rv ON rv.id = s.reviewed_by_user_id
         WHERE s.student_id = ?
         LIMIT 1'
    );
    $stmt->execute([$studentId]);
    $submission = $stmt->fetch();
    return $submission ?: null;
}

function new_school_fetch_students_by_school_id(int $schoolId): array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email,
                (SELECT COUNT(*) FROM new_school_business_interviews bi WHERE bi.student_id = s.id) AS interview_count,
                (SELECT COUNT(*) FROM new_school_submissions sub WHERE sub.student_id = s.id) AS has_submission
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.school_id = ?
         ORDER BY s.created_at DESC'
    );
    $stmt->execute([$schoolId]);
    return $stmt->fetchAll();
}

function new_school_fetch_students_by_teacher_id(int $teacherId): array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email,
                (SELECT COUNT(*) FROM new_school_business_interviews bi WHERE bi.student_id = s.id) AS interview_count,
                (SELECT COUNT(*) FROM new_school_submissions sub WHERE sub.student_id = s.id) AS has_submission
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         WHERE s.teacher_id = ?
         ORDER BY s.created_at DESC'
    );
    $stmt->execute([$teacherId]);
    return $stmt->fetchAll();
}

function new_school_fetch_all_schools(bool $approvedOnly = false): array
{
    $sql = 'SELECT id, school_name, school_address, zip_code, school_district, main_phone, principal_name, administrator_name, administrator_email, administrator_phone, school_website, status, origin, claim_status, claimed_at, created_at, updated_at
            FROM new_school_schools';
    if ($approvedOnly) {
        $sql .= ' WHERE status = "approved"';
    }
    $sql .= ' ORDER BY school_name ASC';

    return db()->query($sql)->fetchAll();
}

function new_school_fetch_all_teachers(bool $approvedOnly = false): array
{
    $sql = '
        SELECT t.id, t.user_id, t.school_id, t.teacher_full_name, t.school_email, t.phone_number, t.role_department,
               t.grade_level_supported, t.status, t.created_at, t.updated_at,
               s.school_name AS linked_school_name,
               s.status AS linked_school_status,
               u.avatar_url AS avatar_url
        FROM new_school_teachers t
        LEFT JOIN new_school_schools s ON s.id = t.school_id
        LEFT JOIN users u ON u.id = t.user_id';

    if ($approvedOnly) {
        $sql .= ' WHERE t.status = "approved" AND s.status = "approved"';
    }

    $sql .= ' ORDER BY s.school_name ASC, t.teacher_full_name ASC';

    return db()->query($sql)->fetchAll();
}

function new_school_fetch_teachers_for_school(int $schoolId): array
{
    $stmt = db()->prepare(
        'SELECT t.id, t.user_id, t.school_id, t.teacher_full_name, t.school_email, t.phone_number, t.role_department,
                t.grade_level_supported, t.status, t.created_at, t.updated_at,
                s.school_name AS linked_school_name,
                s.status AS linked_school_status,
                COUNT(DISTINCT st.id) AS students_total,
                SUM(CASE WHEN st.parent_consent_status = "approved" THEN 1 ELSE 0 END) AS parent_approved,
                SUM(CASE WHEN st.school_approval_status = "approved" THEN 1 ELSE 0 END) AS school_approved,
                SUM(CASE WHEN st.teacher_approval_status = "approved" THEN 1 ELSE 0 END) AS teacher_approved,
                COUNT(DISTINCT sub.id) AS submissions,
                u.avatar_url AS avatar_url
         FROM new_school_teachers t
         LEFT JOIN new_school_schools s ON s.id = t.school_id
         LEFT JOIN users u ON u.id = t.user_id
         LEFT JOIN new_school_students st ON st.teacher_id = t.id
         LEFT JOIN new_school_submissions sub ON sub.student_id = st.id
         WHERE t.school_id = ?
         GROUP BY t.id, t.user_id, t.school_id, t.teacher_full_name, t.school_email, t.phone_number, t.role_department,
                  t.grade_level_supported, t.status, t.created_at, t.updated_at, s.school_name, s.status, u.avatar_url
         ORDER BY submissions DESC, teacher_approved DESC, students_total DESC, t.teacher_full_name ASC'
    );
    $stmt->execute([$schoolId]);
    return $stmt->fetchAll();
}

function new_school_fetch_students_for_school(array $school): array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email, u.avatar_url AS avatar_url,
                t.teacher_full_name AS teacher_full_name,
                t.status AS teacher_status,
                sc.status AS school_status,
                (SELECT COUNT(*) FROM new_school_business_interviews bi WHERE bi.student_id = s.id) AS interview_count,
                (SELECT COUNT(*) FROM new_school_submissions sub WHERE sub.student_id = s.id) AS has_submission,
                (SELECT sub.score FROM new_school_submissions sub WHERE sub.student_id = s.id LIMIT 1) AS submission_score,
                (SELECT sub.rank_position FROM new_school_submissions sub WHERE sub.student_id = s.id LIMIT 1) AS submission_rank_position
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         LEFT JOIN new_school_teachers t ON t.id = s.teacher_id
         LEFT JOIN new_school_schools sc ON sc.id = s.school_id
         WHERE s.school_id = ? OR s.school_name = ?
         ORDER BY s.created_at DESC'
    );
    $stmt->execute([(int) $school['id'], (string) $school['school_name']]);
    return $stmt->fetchAll();
}

function new_school_fetch_students_for_teacher(array $teacher): array
{
    $stmt = db()->prepare(
        'SELECT s.*, u.full_name AS user_full_name, u.email AS user_email, u.avatar_url AS avatar_url,
                t.teacher_full_name AS teacher_full_name,
                t.status AS teacher_status,
                sc.status AS school_status,
                (SELECT COUNT(*) FROM new_school_business_interviews bi WHERE bi.student_id = s.id) AS interview_count,
                (SELECT COUNT(*) FROM new_school_submissions sub WHERE sub.student_id = s.id) AS has_submission,
                (SELECT sub.score FROM new_school_submissions sub WHERE sub.student_id = s.id LIMIT 1) AS submission_score,
                (SELECT sub.rank_position FROM new_school_submissions sub WHERE sub.student_id = s.id LIMIT 1) AS submission_rank_position
         FROM new_school_students s
         INNER JOIN users u ON u.id = s.user_id
         LEFT JOIN new_school_teachers t ON t.id = s.teacher_id
         LEFT JOIN new_school_schools sc ON sc.id = s.school_id
         WHERE s.teacher_id = ?
            OR ((s.teacher_id IS NULL OR s.teacher_id = 0) AND (s.school_id = ? OR s.school_name = ?))
         ORDER BY s.created_at DESC'
    );
    $stmt->execute([(int) $teacher['id'], (int) $teacher['school_id'], (string) ($teacher['linked_school_name'] ?? '')]);
    return $stmt->fetchAll();
}

/**
 * Top-10 boards. $anonymize = true is the signed-out public view: it never carries a
 * child's or a teacher's name (or the principal's) - only an anonymous rank label, the
 * school (an institution) and the counts. Signed-in dashboards keep the named rows.
 */
function new_school_public_leaderboards(bool $anonymize = false): array
{
    $students = db()->query(
        'SELECT s.id, s.full_name AS label, s.grade_level, s.teacher_id, s.school_id, s.parent_consent_status, s.school_approval_status,
                s.teacher_approval_status, s.submission_status,
                (SELECT sc.school_name FROM new_school_schools sc WHERE sc.id = s.school_id) AS school_name,
                (SELECT COUNT(*) FROM new_school_business_interviews bi WHERE bi.student_id = s.id) AS interview_count,
                (SELECT COUNT(*) FROM new_school_submissions sub WHERE sub.student_id = s.id) AS has_submission,
                (SELECT sub.score FROM new_school_submissions sub WHERE sub.student_id = s.id LIMIT 1) AS submission_score,
                (SELECT sub.rank_position FROM new_school_submissions sub WHERE sub.student_id = s.id LIMIT 1) AS submission_rank_position,
                s.created_at
         FROM new_school_students s
         ORDER BY s.created_at DESC'
    )->fetchAll();
    $students = array_slice(new_school_rank_students($students), 0, 10);

    $boards = [
        'schools' => db()->query(
            'SELECT sc.id, sc.school_name AS label, sc.principal_name,
                    COUNT(DISTINCT st.id) AS students,
                    SUM(CASE WHEN st.parent_consent_status = "approved" THEN 1 ELSE 0 END) AS parent_approved,
                    SUM(CASE WHEN st.school_approval_status = "approved" THEN 1 ELSE 0 END) AS school_approved,
                    SUM(CASE WHEN st.teacher_approval_status = "approved" THEN 1 ELSE 0 END) AS teacher_approved,
                    COUNT(DISTINCT sub.id) AS submissions
             FROM new_school_schools sc
             LEFT JOIN new_school_students st ON st.school_id = sc.id
             LEFT JOIN new_school_submissions sub ON sub.student_id = st.id
             GROUP BY sc.id, sc.school_name, sc.principal_name
             ORDER BY submissions DESC, teacher_approved DESC, students DESC
             LIMIT 10'
        )->fetchAll(),
        'teachers' => db()->query(
            'SELECT t.id, t.teacher_full_name AS label,
                    (SELECT sc.school_name FROM new_school_schools sc WHERE sc.id = t.school_id) AS school_name,
                    COUNT(DISTINCT st.id) AS students,
                    SUM(CASE WHEN st.parent_consent_status = "approved" THEN 1 ELSE 0 END) AS parent_approved,
                    SUM(CASE WHEN st.school_approval_status = "approved" THEN 1 ELSE 0 END) AS school_approved,
                    SUM(CASE WHEN st.teacher_approval_status = "approved" THEN 1 ELSE 0 END) AS teacher_approved,
                    COUNT(DISTINCT sub.id) AS submissions
             FROM new_school_teachers t
             LEFT JOIN new_school_students st ON st.teacher_id = t.id
             LEFT JOIN new_school_submissions sub ON sub.student_id = st.id
             GROUP BY t.id, t.teacher_full_name
             ORDER BY submissions DESC, teacher_approved DESC, students DESC
             LIMIT 10'
        )->fetchAll(),
        'students' => $students,
    ];

    if ($anonymize) {
        $anonStudents = [];
        foreach ($boards['students'] as $i => $r) {
            $anonStudents[] = [
                'id' => (int) ($r['id'] ?? 0),
                'label' => 'Student #' . ($i + 1),
                'school_name' => $r['school_name'] ?? null,
                'rank_position' => $r['rank_position'] ?? ($i + 1),
                'final_score' => $r['final_score'] ?? null,
                'student_points' => $r['student_points'] ?? null,
                'interview_count' => (int) ($r['interview_count'] ?? 0),
            ];
        }
        $boards['students'] = $anonStudents;
        $boards['teachers'] = array_map(static fn(array $r, int $i): array => [
            'id' => (int) ($r['id'] ?? 0),
            'label' => 'Teacher #' . ($i + 1),
            'school_name' => $r['school_name'] ?? null,
            'students' => (int) ($r['students'] ?? 0),
            'submissions' => (int) ($r['submissions'] ?? 0),
        ], $boards['teachers'], array_keys($boards['teachers']));
        $boards['schools'] = array_map(static function (array $r): array {
            unset($r['principal_name']);
            return $r;
        }, $boards['schools']);
    }

    return $boards;
}

function new_school_fetch_winner_by_student_id(int $studentId): ?array
{
    $stmt = db()->prepare(
        'SELECT * FROM new_school_winners WHERE student_id = ? LIMIT 1'
    );
    $stmt->execute([$studentId]);
    $winner = $stmt->fetch();
    return $winner ?: null;
}

function new_school_refresh_student_status(int $studentId): ?array
{
    $student = new_school_fetch_student_by_id($studentId);
    if (!$student) {
        return null;
    }

    // Referral reward: once the invited friend is teacher-approved, the referrer earns points.
    // This runs on every status refresh, so it also self-corrects: if a friend who was
    // approved is later rejected/un-linked, the previously awarded points are revoked.
    // Both paths are idempotent (the ledger UNIQUE key prevents double awards; the clear
    // is a no-op when there is nothing to remove).
    if (!empty($student['referred_by_student_id'])) {
        if (($student['teacher_approval_status'] ?? '') === 'approved') {
            new_school_points_award('student', (int) $student['referred_by_student_id'], 'referral', $studentId, 'auto', NS_POINTS_STUDENT_REFERRAL);
        } else {
            new_school_points_clear('referral', $studentId, 'auto');
        }
    }

    $interviewCount = new_school_student_interview_count($studentId);
    $submission = new_school_fetch_submission_by_student_id($studentId);

    $submissionStatus = 'locked';
    if ($submission) {
        $submissionStatus = in_array((string) $submission['status'], ['approved', 'winner'], true) ? 'complete' : 'submitted';
    } elseif (
        ($student['teacher_approval_status'] ?? '') === 'approved'
        && $interviewCount >= 10
    ) {
        $submissionStatus = 'eligible';
    }

    $overall = new_school_overall_status(array_merge($student, ['submission_status' => $submissionStatus]), $interviewCount);

    $stmt = db()->prepare(
        'UPDATE new_school_students
         SET submission_status = ?, overall_status = ?, updated_at = NOW()
         WHERE id = ?'
    );
    $stmt->execute([$submissionStatus, $overall, $studentId]);

    return new_school_fetch_student_by_id($studentId);
}

function new_school_public_summary(): array
{
    $count = static fn(string $sql): int => (int) db()->query($sql)->fetchColumn();
    return [
        'students' => $count('SELECT COUNT(*) FROM new_school_students'),
        'parents' => $count('SELECT COUNT(*) FROM new_school_parents'),
        'schools' => $count('SELECT COUNT(*) FROM new_school_schools'),
        'teachers' => $count('SELECT COUNT(*) FROM new_school_teachers'),
        'businesses' => $count('SELECT COUNT(*) FROM new_school_business_interviews'),
        'submissions' => $count('SELECT COUNT(*) FROM new_school_submissions'),
        'winners' => $count('SELECT COUNT(*) FROM new_school_winners'),
    ];
}

function user_access_rank(?array $user): int
{
    if (!$user) {
        return 0;
    }
    if (in_array((string) $user['role'], ['vip', 'editor', 'admin', 'super_admin'], true)) {
        return 2;
    }
    return 1;
}

function community_can_view(string $audience, ?array $user): bool
{
    $rank = user_access_rank($user);
    return match ($audience) {
        'public' => true,
        'member' => $rank >= 1,
        'vip'    => $rank >= 2,
        default  => false,
    };
}

function event_confirmation_code(): string
{
    return 'EV-' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function normalized_order_items(array $items): array
{
    $catalog = storefront_catalog();
    $normalized = [];

    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = trim((string) ($item['id'] ?? ''));
        $qty = (int) ($item['qty'] ?? 0);
        $size = trim((string) ($item['size'] ?? ''));

        if ($id === '' || !isset($catalog[$id]) || $qty <= 0) {
            continue;
        }

        $product = $catalog[$id];
        if ((string) ($product['visibility'] ?? 'live') !== 'live') {
            continue;
        }

        $normalized[] = [
            'id' => $id,
            'name' => $product['name'],
            'size' => $size !== '' ? $size : 'Default',
            'qty' => $qty,
            'price' => $product['price'],
        ];
    }

    return $normalized;
}

function calculate_order_totals(array $items, string $promoCode = ''): array
{
    $subtotal = 0.0;
    foreach ($items as $item) {
        $subtotal += ((float) $item['price']) * ((int) $item['qty']);
    }

    $promo = strtoupper(trim($promoCode));
    $discountRate = match ($promo) {
        'LEGACY10' => 0.10,
        'COMMUNITY' => 0.15,
        default => 0.0,
    };

    $discount = round($subtotal * $discountRate, 2);
    $shipping = ($subtotal >= 75 || $subtotal <= 0) ? 0.0 : 6.5;
    $tax = round(($subtotal - $discount) * 0.0875, 2);
    $total = round($subtotal - $discount + $shipping + $tax, 2);

    return [
        'subtotal' => round($subtotal, 2),
        'discount' => $discount,
        'shipping' => $shipping,
        'tax' => $tax,
        'total' => $total,
        'promo_code' => $promo,
    ];
}

function mail_timeout_seconds(): int
{
    return max(1, (int) env('MAIL_TIMEOUT_SECONDS', '8'));
}

function mail_from_address(): string
{
    $from = trim((string) env('MAIL_FROM_ADDRESS', ''));
    if ($from !== '') {
        return $from;
    }

    $legacy = trim((string) env('MAIL_FROM', ''));
    if ($legacy !== '') {
        return $legacy;
    }

    $username = trim((string) env('MAIL_USERNAME', ''));
    return $username !== '' ? $username : 'no-reply@frantzcoutard.com';
}

function mail_from_name(): string
{
    $name = trim((string) env('MAIL_FROM_NAME', ''));
    if ($name !== '') {
        return $name;
    }

    return 'FrantzCoutard';
}

function mail_allow_php_fallback(): bool
{
    return filter_var(env('MAIL_ALLOW_PHP_FALLBACK', 'false'), FILTER_VALIDATE_BOOLEAN);
}

function mail_verify_peer(): bool
{
    return filter_var(env('MAIL_VERIFY_PEER', 'false'), FILTER_VALIDATE_BOOLEAN);
}

function mail_smtp_configured(): bool
{
    return trim((string) env('MAIL_HOST', '')) !== ''
        && trim((string) env('MAIL_USERNAME', '')) !== ''
        && (string) env('MAIL_PASSWORD', '') !== '';
}

function mail_normalize_password(string $password): string
{
    return preg_replace('/\s+/', '', trim($password)) ?? trim($password);
}

function mail_smtp_crypto_method(): int
{
    $method = 0;
    foreach ([
        'STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT',
        'STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT',
        'STREAM_CRYPTO_METHOD_TLS_CLIENT',
    ] as $const) {
        if (defined($const)) {
            $method |= constant($const);
        }
    }

    return $method !== 0 ? $method : STREAM_CRYPTO_METHOD_TLS_CLIENT;
}

function mail_smtp_candidates(string $host, int $port, string $encryption): array
{
    $host = trim($host);
    $encryption = strtolower(trim($encryption));
    $candidates = [];

    if ($host !== '' && $port > 0) {
        $candidates[] = [$host, $port, $encryption];
    }

    if (str_contains(strtolower($host), 'gmail.com')) {
        if ($port === 587 && $encryption === 'tls') {
            $candidates[] = [$host, 465, 'ssl'];
        } elseif ($port === 465 && $encryption === 'ssl') {
            $candidates[] = [$host, 587, 'tls'];
        }
    }

    return array_values(array_unique($candidates, SORT_REGULAR));
}

function mail_smtp_log_failure(string $stage, string $detail): void
{
    error_log('[mail][' . $stage . '] ' . $detail);
}

function mail_encode_header(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }

    if (function_exists('mb_encode_mimeheader')) {
        $encoded = mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
        if (is_string($encoded) && $encoded !== '') {
            return $encoded;
        }
    }

    return $value;
}

function mail_prepare_body(string $bodyText): string
{
    $normalized = str_replace(["\r\n", "\r"], "\n", $bodyText);
    $lines = explode("\n", $normalized);
    foreach ($lines as &$line) {
        if ($line !== '' && isset($line[0]) && $line[0] === '.') {
            $line = '.' . $line;
        }
    }
    unset($line);

    return implode("\r\n", $lines);
}

function mail_provider(): string
{
    $provider = strtolower(trim((string) env('MAIL_PROVIDER', '')));
    $provider = str_replace(['-', ' '], '_', $provider);

    if (in_array($provider, ['gmail', 'gmailapi', 'gmail_api'], true)) {
        return 'gmail_api';
    }

    if (in_array($provider, ['smtp', 'php'], true)) {
        return $provider;
    }

    if ($provider !== '') {
        return $provider;
    }

    if (mail_gmail_configured()) {
        return 'gmail_api';
    }

    if (mail_smtp_configured()) {
        return 'smtp';
    }

    return 'php';
}

function mail_google_client_id(): string
{
    return trim((string) env('GOOGLE_CLIENT_ID', ''));
}

function mail_google_client_secret(): string
{
    return trim((string) env('GOOGLE_CLIENT_SECRET', ''));
}

function mail_google_refresh_token(): string
{
    return trim((string) env('GOOGLE_REFRESH_TOKEN', ''));
}

function mail_gmail_configured(): bool
{
    return mail_google_client_id() !== ''
        && mail_google_client_secret() !== ''
        && mail_google_refresh_token() !== '';
}

function mail_base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

/**
 * Build a full RFC822 message.
 *  - text only                     -> single text/plain part
 *  - text + html                   -> multipart/alternative
 *  - + inline images (item['cid']) -> multipart/related wrapping the alternative
 *  - + regular attachments          -> multipart/mixed wrapping the above
 * Each attachment/image item: ['filename','mime','data'(binary)] and, for an
 * inline image, ['cid' => string, 'inline' => true] referenced from the HTML
 * as <img src="cid:the-cid">.
 */
function mail_build_message(string $to, string $subject, string $bodyText, ?string $bodyHtml = null, array $attachments = []): string
{
    $fromAddress = mail_from_address();
    $fromName = mail_from_name();
    $eol = "\r\n";

    $headers = [
        'From: ' . mail_encode_header($fromName) . ' <' . $fromAddress . '>',
        'To: <' . $to . '>',
        'Subject: ' . mail_encode_header($subject),
        'MIME-Version: 1.0',
    ];

    // Split inline images (have a cid) from regular file attachments.
    $inline = [];
    $files = [];
    foreach ($attachments as $att) {
        if (!empty($att['cid'])) {
            $inline[] = $att;
        } else {
            $files[] = $att;
        }
    }

    // 1) The message body: alternative (text+html) or a bare text part.
    $textPart = 'Content-Type: text/plain; charset=UTF-8' . $eol
        . 'Content-Transfer-Encoding: 8bit' . $eol . $eol
        . mail_prepare_body($bodyText);

    if ($bodyHtml !== null && trim($bodyHtml) !== '') {
        $altBoundary = 'alt_' . bin2hex(random_bytes(12));
        $htmlPart = 'Content-Type: text/html; charset=UTF-8' . $eol
            . 'Content-Transfer-Encoding: 8bit' . $eol . $eol
            . mail_prepare_body($bodyHtml);
        $content = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"' . $eol . $eol
            . '--' . $altBoundary . $eol . $textPart . $eol
            . '--' . $altBoundary . $eol . $htmlPart . $eol
            . '--' . $altBoundary . '--';
    } else {
        $content = $textPart;
    }

    // 2) Wrap in multipart/related when there are inline images.
    if (!empty($inline)) {
        $relBoundary = 'rel_' . bin2hex(random_bytes(12));
        $related = 'Content-Type: multipart/related; boundary="' . $relBoundary . '"' . $eol . $eol
            . '--' . $relBoundary . $eol . $content . $eol;
        foreach ($inline as $img) {
            $cid = str_replace(['"', '<', '>', "\r", "\n"], '', (string) ($img['cid'] ?? ''));
            $mime = (string) ($img['mime'] ?? 'application/octet-stream');
            $related .= '--' . $relBoundary . $eol
                . 'Content-Type: ' . $mime . $eol
                . 'Content-Transfer-Encoding: base64' . $eol
                . 'Content-ID: <' . $cid . '>' . $eol
                . 'Content-Disposition: inline; filename="' . $cid . '"' . $eol . $eol
                . chunk_split(base64_encode((string) ($img['data'] ?? ''))) . $eol;
        }
        $related .= '--' . $relBoundary . '--';
        $content = $related;
    }

    // 3) Wrap in multipart/mixed when there are regular attachments.
    if (!empty($files)) {
        $mixBoundary = 'mix_' . bin2hex(random_bytes(12));
        $body = '--' . $mixBoundary . $eol . $content . $eol;
        foreach ($files as $att) {
            $filename = str_replace(['"', "\r", "\n"], '', (string) ($att['filename'] ?? 'attachment'));
            $mime = (string) ($att['mime'] ?? 'application/octet-stream');
            $body .= '--' . $mixBoundary . $eol
                . 'Content-Type: ' . $mime . '; name="' . $filename . '"' . $eol
                . 'Content-Transfer-Encoding: base64' . $eol
                . 'Content-Disposition: attachment; filename="' . $filename . '"' . $eol . $eol
                . chunk_split(base64_encode((string) ($att['data'] ?? ''))) . $eol;
        }
        $body .= '--' . $mixBoundary . '--';
        $headers[] = 'Content-Type: multipart/mixed; boundary="' . $mixBoundary . '"';
        return implode($eol, $headers) . $eol . $eol . $body;
    }

    return implode($eol, $headers) . $eol . $content;
}

function mail_http_request(string $url, string $method, ?string $body = null, array $headers = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('cURL extension is required for Gmail API mail transport.');
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize HTTP client.');
    }

    $method = strtoupper(trim($method));
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => mail_timeout_seconds(),
        CURLOPT_TIMEOUT => max(10, mail_timeout_seconds() * 4),
        CURLOPT_SSL_VERIFYPEER => mail_verify_peer(),
        CURLOPT_SSL_VERIFYHOST => mail_verify_peer() ? 2 : 0,
    ];

    if ($body !== null) {
        $options[CURLOPT_POSTFIELDS] = $body;
    }

    curl_setopt_array($curl, $options);
    $responseBody = curl_exec($curl);
    $error = curl_error($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);

    return [
        'ok' => $error === '' && $responseBody !== false && $status >= 200 && $status < 300,
        'status' => $status,
        'body' => is_string($responseBody) ? $responseBody : '',
        'error' => $error,
    ];
}

function mail_gmail_access_token(): string
{
    static $cachedToken = '';
    static $expiresAt = 0;

    if ($cachedToken !== '' && time() < ($expiresAt - 60)) {
        return $cachedToken;
    }

    if (!mail_gmail_configured()) {
        return '';
    }

    $response = mail_http_request(
        'https://oauth2.googleapis.com/token',
        'POST',
        http_build_query([
            'client_id' => mail_google_client_id(),
            'client_secret' => mail_google_client_secret(),
            'refresh_token' => mail_google_refresh_token(),
            'grant_type' => 'refresh_token',
        ], '', '&', PHP_QUERY_RFC3986),
        [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ]
    );

    if (!$response['ok']) {
        $detail = $response['error'] !== '' ? $response['error'] : $response['body'];
        mail_smtp_log_failure('gmail-token', $detail !== '' ? $detail : 'Token exchange failed.');
        return '';
    }

    $data = json_decode($response['body'], true);
    if (!is_array($data) || empty($data['access_token'])) {
        $detail = $response['body'] !== '' ? $response['body'] : 'Invalid token response.';
        mail_smtp_log_failure('gmail-token', $detail);
        return '';
    }

    $cachedToken = (string) $data['access_token'];
    $expiresIn = max(60, (int) ($data['expires_in'] ?? 3600));
    $expiresAt = time() + $expiresIn;

    return $cachedToken;
}

function mail_gmail_send_message(string $to, string $subject, string $bodyText, ?string $bodyHtml = null, array $attachments = []): bool
{
    $accessToken = mail_gmail_access_token();
    if ($accessToken === '') {
        return false;
    }

    $payload = json_encode([
        'raw' => mail_base64url_encode(mail_build_message($to, $subject, $bodyText, $bodyHtml, $attachments)),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($payload === false) {
        mail_smtp_log_failure('gmail-api', 'Unable to encode Gmail API payload.');
        return false;
    }

    $response = mail_http_request(
        'https://gmail.googleapis.com/gmail/v1/users/me/messages/send',
        'POST',
        $payload,
        [
            'Accept: application/json',
            'Authorization: Bearer ' . $accessToken,
            'Content-Type: application/json; charset=UTF-8',
        ]
    );

    if (!$response['ok']) {
        $detail = $response['error'] !== '' ? $response['error'] : $response['body'];
        mail_smtp_log_failure('gmail-api', $detail !== '' ? $detail : 'Gmail API send failed.');
        return false;
    }

    return true;
}

function mail_transport_retryable(): bool
{
    return mail_smtp_configured() || mail_gmail_configured() || mail_allow_php_fallback();
}

function mail_smtp_read_response($socket): array
{
    $lines = [];
    $code = null;

    while (!feof($socket)) {
        $line = fgets($socket, 512);
        if ($line === false) {
            break;
        }

        $lines[] = rtrim($line, "\r\n");
        if (preg_match('/^(\d{3})([ -])/', $line, $matches)) {
            $code = (int) $matches[1];
            if ($matches[2] === ' ') {
                break;
            }
        }
    }

    return ['code' => $code, 'lines' => $lines];
}

function mail_smtp_expect($socket, array $expectedCodes, string $stage): void
{
    $response = mail_smtp_read_response($socket);
    if (!in_array($response['code'], $expectedCodes, true)) {
        throw new RuntimeException($stage . ' failed: ' . implode(' | ', $response['lines']));
    }
}

function mail_smtp_send($socket, string $command, array $expectedCodes, string $stage): void
{
    if (fwrite($socket, $command . "\r\n") === false) {
        throw new RuntimeException($stage . ' failed: unable to write command.');
    }

    mail_smtp_expect($socket, $expectedCodes, $stage);
}

function mail_php_binary(): string
{
    $candidates = [];
    $binary = trim((string) (defined('PHP_BINARY') ? PHP_BINARY : ''));
    if ($binary !== '') {
        $candidates[] = $binary;
    }

    $bindir = trim((string) (defined('PHP_BINDIR') ? PHP_BINDIR : ''));
    if ($bindir !== '') {
        $candidates[] = $bindir . DIRECTORY_SEPARATOR . 'php.exe';
        $candidates[] = $bindir . DIRECTORY_SEPARATOR . 'php';
    }

    foreach ($candidates as $candidate) {
        if ($candidate !== '' && is_file($candidate)) {
            return $candidate;
        }
    }

    return $binary !== '' ? $binary : 'php';
}

function mail_queue_max_attempts(): int
{
    return max(1, (int) env('MAIL_MAX_ATTEMPTS', '3'));
}

function mail_queue_retry_delay_seconds(int $attempts): int
{
    $attempts = max(1, $attempts);
    return min(300, max(30, 30 * $attempts));
}

function mail_queue_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }

    db()->exec(
        "CREATE TABLE IF NOT EXISTS mail_outbox (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            message_kind VARCHAR(40) NOT NULL DEFAULT 'notification',
            recipient_email VARCHAR(160) NOT NULL,
            subject VARCHAR(255) NOT NULL,
            body_text LONGTEXT NOT NULL,
            body_html LONGTEXT DEFAULT NULL,
            attachments_json LONGTEXT DEFAULT NULL,
            status ENUM('queued','sending','retry','sent','failed') NOT NULL DEFAULT 'queued',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_error TEXT DEFAULT NULL,
            next_attempt_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sent_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_mail_outbox_status_next (status, next_attempt_at, created_at),
            INDEX idx_mail_outbox_kind_status (message_kind, status, created_at),
            INDEX idx_mail_outbox_recipient (recipient_email, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Backfill columns on installs whose mail_outbox predates HTML/attachment support.
    foreach (['body_html' => 'LONGTEXT DEFAULT NULL', 'attachments_json' => 'LONGTEXT DEFAULT NULL'] as $col => $definition) {
        $exists = db()->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = "mail_outbox" AND column_name = ?'
        );
        $exists->execute([$col]);
        if ((int) $exists->fetchColumn() === 0) {
            db()->exec("ALTER TABLE mail_outbox ADD COLUMN {$col} {$definition}");
        }
    }

    $ready = true;
}

function mail_queue_spawn_worker(): bool
{
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
        return false;
    }

    $script = realpath(__DIR__ . '/mail_worker.php') ?: (__DIR__ . '/mail_worker.php');
    if (!is_file($script)) {
        mail_smtp_log_failure('queue-spawn', 'Mail worker script is missing.');
        return false;
    }

    $phpBinary = mail_php_binary();
    $command = PHP_OS_FAMILY === 'Windows'
        ? 'cmd /d /s /c start "" /B ' . escapeshellarg($phpBinary) . ' ' . escapeshellarg($script) . ' --drain-mail-queue >NUL 2>&1'
        : escapeshellarg($phpBinary) . ' ' . escapeshellarg($script) . ' --drain-mail-queue >/dev/null 2>&1 &';

    if (function_exists('popen')) {
        $handle = @popen($command, 'r');
        if ($handle !== false) {
            @pclose($handle);
            return true;
        }
    }

    if (function_exists('proc_open')) {
        $descriptorSpec = [
            0 => ['pipe', 'r'],
            1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a'],
            2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a'],
        ];
        $process = @proc_open($command, $descriptorSpec, $pipes);
        if (is_resource($process)) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            @proc_close($process);
            return true;
        }
    }

    mail_smtp_log_failure('queue-spawn', 'Unable to launch the mail worker.');
    return false;
}

function mail_queue_enqueue(string $kind, string $to, string $subject, string $bodyText, ?string $bodyHtml = null, array $attachments = []): bool
{
    $kind = trim($kind) !== '' ? trim($kind) : 'notification';
    $to = trim($to);
    $subject = trim($subject);
    $bodyText = rtrim($bodyText);

    if ($to === '' || $subject === '' || $bodyText === '') {
        return false;
    }

    try {
        mail_queue_ensure_schema();
        // Binary attachment data can't live in JSON directly — base64 it for storage.
        $storable = [];
        foreach ($attachments as $a) {
            $item = [
                'filename' => (string) ($a['filename'] ?? 'attachment'),
                'mime' => (string) ($a['mime'] ?? 'application/octet-stream'),
                'data_b64' => base64_encode((string) ($a['data'] ?? '')),
            ];
            if (!empty($a['cid'])) {
                $item['cid'] = (string) $a['cid'];
                $item['inline'] = true;
            }
            $storable[] = $item;
        }
        $attachmentsJson = !empty($storable)
            ? json_encode($storable, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $stmt = db()->prepare(
            'INSERT INTO mail_outbox (message_kind, recipient_email, subject, body_text, body_html, attachments_json, status, attempts, last_error, next_attempt_at)
             VALUES (?, ?, ?, ?, ?, ?, \'queued\', 0, NULL, NOW())'
        );
        $stmt->execute([$kind, $to, $subject, $bodyText, ($bodyHtml !== null && trim($bodyHtml) !== '') ? $bodyHtml : null, $attachmentsJson]);
        mail_queue_spawn_worker();
        // Windows/WAMP under Apache cannot reliably launch the detached worker
        // (popen + `start` silently no-ops as a service), so queued mail would
        // sit forever. Fall back to a short, best-effort inline drain on the web
        // request. The atomic FOR UPDATE claim keeps this safe if the spawned
        // worker also runs. Disable with MAIL_INLINE_DRAIN=false where a real
        // cron/scheduled task drains the queue instead.
        if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg'
            && filter_var(env('MAIL_INLINE_DRAIN', 'true'), FILTER_VALIDATE_BOOLEAN)) {
            try {
                mail_queue_drain(10, 12);
            } catch (Throwable $e) {
                mail_smtp_log_failure('queue-inline', $e->getMessage());
            }
        }
        return true;
    } catch (Throwable $e) {
        mail_smtp_log_failure('queue', $e->getMessage());
        return false;
    }
}

function mail_queue_claim_next(): ?array
{
    mail_queue_ensure_schema();
    $pdo = db();
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->query(
            "SELECT id, message_kind, recipient_email, subject, body_text, body_html, attachments_json, attempts
             FROM mail_outbox
             WHERE (
                    status = 'queued'
                    OR (status = 'retry' AND next_attempt_at <= NOW())
                    OR (status = 'sending' AND updated_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE))
                   )
             ORDER BY next_attempt_at ASC, created_at ASC, id ASC
             LIMIT 1
             FOR UPDATE"
        );
        $mail = $stmt->fetch();
        if (!$mail) {
            $pdo->commit();
            return null;
        }

        $update = $pdo->prepare(
            "UPDATE mail_outbox
             SET status = 'sending',
                 attempts = attempts + 1,
                 next_attempt_at = DATE_ADD(NOW(), INTERVAL 15 MINUTE),
                 updated_at = NOW()
             WHERE id = ?"
        );
        $update->execute([(int) $mail['id']]);

        $pdo->commit();
        $mail['attempts'] = (int) $mail['attempts'] + 1;
        return $mail;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function mail_queue_mark_sent(int $mailId): void
{
    $stmt = db()->prepare(
        "UPDATE mail_outbox
         SET status = 'sent',
             sent_at = NOW(),
             last_error = NULL,
             updated_at = NOW()
         WHERE id = ?"
    );
    $stmt->execute([$mailId]);
}

function mail_queue_mark_retry(int $mailId, int $attempts, string $reason): string
{
    $retryable = mail_transport_retryable();
    $status = ($retryable && $attempts < mail_queue_max_attempts()) ? 'retry' : 'failed';
    $nextAttemptAt = $status === 'retry'
        ? date('Y-m-d H:i:s', time() + mail_queue_retry_delay_seconds($attempts))
        : date('Y-m-d H:i:s');

    $stmt = db()->prepare(
        "UPDATE mail_outbox
         SET status = ?,
             last_error = ?,
             next_attempt_at = ?,
             updated_at = NOW()
         WHERE id = ?"
    );
    $error = function_exists('mb_substr') ? mb_substr($reason, 0, 2000) : substr($reason, 0, 2000);
    $stmt->execute([$status, $error, $nextAttemptAt, $mailId]);

    return $status;
}

function mail_queue_drain(int $limit = 10, int $timeBudgetSeconds = 15): array
{
    $limit = max(1, $limit);
    $timeBudgetSeconds = max(1, $timeBudgetSeconds);
    $deadline = microtime(true) + $timeBudgetSeconds;
    $stats = [
        'sent' => 0,
        'retry' => 0,
        'failed' => 0,
        'processed' => 0,
    ];

    while ($limit-- > 0 && microtime(true) < $deadline) {
        $mail = mail_queue_claim_next();
        if ($mail === null) {
            break;
        }

        $stats['processed']++;
        $bodyHtml = isset($mail['body_html']) && $mail['body_html'] !== null && $mail['body_html'] !== ''
            ? (string) $mail['body_html']
            : null;
        $attachments = [];
        if (!empty($mail['attachments_json'])) {
            $decoded = json_decode((string) $mail['attachments_json'], true);
            if (is_array($decoded)) {
                foreach ($decoded as $a) {
                    $item = [
                        'filename' => (string) ($a['filename'] ?? 'attachment'),
                        'mime' => (string) ($a['mime'] ?? 'application/octet-stream'),
                        'data' => base64_decode((string) ($a['data_b64'] ?? '')),
                    ];
                    if (!empty($a['cid'])) {
                        $item['cid'] = (string) $a['cid'];
                        $item['inline'] = true;
                    }
                    $attachments[] = $item;
                }
            }
        }
        $ok = send_mail_message((string) $mail['recipient_email'], (string) $mail['subject'], (string) $mail['body_text'], $bodyHtml, $attachments);
        if ($ok) {
            mail_queue_mark_sent((int) $mail['id']);
            $stats['sent']++;
            continue;
        }

        $status = mail_queue_mark_retry((int) $mail['id'], (int) $mail['attempts'], 'Mail delivery failed.');
        $stats[$status]++;
    }

    return $stats;
}

function send_mail_message(string $to, string $subject, string $bodyText, ?string $bodyHtml = null, array $attachments = []): bool
{
    $to = trim($to);
    if ($to === '') {
        return false;
    }

    $subject = trim($subject);
    $bodyText = rtrim($bodyText);
    $smtpErrors = [];
    $provider = mail_provider();

    try {
        if ($provider === 'gmail_api') {
            if (mail_gmail_configured()) {
                return mail_gmail_send_message($to, $subject, $bodyText, $bodyHtml, $attachments);
            }

            mail_smtp_log_failure('gmail-api', 'Gmail API credentials are missing.');
            return false;
        }

        if (mail_smtp_configured()) {
            $host = trim((string) env('MAIL_HOST', ''));
            $port = (int) env('MAIL_PORT', '587');
            $username = trim((string) env('MAIL_USERNAME', ''));
            $password = mail_normalize_password((string) env('MAIL_PASSWORD', ''));
            $encryption = strtolower(trim((string) env('MAIL_ENCRYPTION', 'tls')));
            $timeout = mail_timeout_seconds();
            $messageBody = mail_build_message($to, $subject, $bodyText, $bodyHtml, $attachments);

            foreach (mail_smtp_candidates($host, $port, $encryption) as [$candidateHost, $candidatePort, $candidateEncryption]) {
                $transport = ($candidateEncryption === 'ssl' && $candidatePort > 0)
                    ? sprintf('ssl://%s:%d', $candidateHost, $candidatePort)
                    : sprintf('tcp://%s:%d', $candidateHost, $candidatePort);
                $context = stream_context_create([
                    'ssl' => [
                        'verify_peer' => mail_verify_peer(),
                        'verify_peer_name' => mail_verify_peer(),
                        'allow_self_signed' => !mail_verify_peer(),
                        'SNI_enabled' => true,
                        'peer_name' => $candidateHost,
                    ],
                ]);
                $socket = @stream_socket_client($transport, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context);
                if (!$socket) {
                    $reason = sprintf('%s:%d (%s) connection failed: %s', $candidateHost, $candidatePort, $candidateEncryption, $errstr !== '' ? $errstr : 'unknown error');
                    $smtpErrors[] = $reason;
                    mail_smtp_log_failure('smtp', $reason);
                    continue;
                }

                try {
                    stream_set_timeout($socket, $timeout);
                    $helo = $_SERVER['SERVER_NAME'] ?? 'localhost';
                    mail_smtp_expect($socket, [220], 'SMTP greeting');
                    mail_smtp_send($socket, 'EHLO ' . $helo, [250], 'SMTP EHLO');

                    if ($candidateEncryption !== 'ssl' && $candidateEncryption !== 'none') {
                        mail_smtp_send($socket, 'STARTTLS', [220], 'SMTP STARTTLS');
                        if (!stream_socket_enable_crypto($socket, true, mail_smtp_crypto_method())) {
                            throw new RuntimeException('SMTP TLS negotiation failed.');
                        }
                        mail_smtp_send($socket, 'EHLO ' . $helo, [250], 'SMTP EHLO after STARTTLS');
                    }

                    if ($username !== '') {
                        mail_smtp_send($socket, 'AUTH LOGIN', [334], 'SMTP AUTH LOGIN');
                        mail_smtp_send($socket, base64_encode($username), [334], 'SMTP AUTH USERNAME');
                        mail_smtp_send($socket, base64_encode($password), [235], 'SMTP AUTH PASSWORD');
                    }

                    mail_smtp_send($socket, 'MAIL FROM:<' . $fromAddress . '>', [250], 'SMTP MAIL FROM');
                    mail_smtp_send($socket, 'RCPT TO:<' . $to . '>', [250, 251], 'SMTP RCPT TO');
                    mail_smtp_send($socket, 'DATA', [354], 'SMTP DATA');

                    $message = $messageBody . "\r\n.";
                    if (fwrite($socket, $message . "\r\n") === false) {
                        throw new RuntimeException('SMTP message write failed.');
                    }
                    mail_smtp_expect($socket, [250], 'SMTP message delivery');
                    mail_smtp_send($socket, 'QUIT', [221], 'SMTP QUIT');
                    return true;
                } catch (Throwable $e) {
                    $reason = sprintf('%s:%d (%s) %s', $candidateHost, $candidatePort, $candidateEncryption, $e->getMessage());
                    $smtpErrors[] = $reason;
                    mail_smtp_log_failure('smtp', $reason);
                } finally {
                    fclose($socket);
                }
            }
        }

        if (mail_allow_php_fallback()) {
            $fromAddress = mail_from_address();
            $fromName = mail_from_name();
            $headers = 'From: ' . mail_encode_header($fromName) . ' <' . $fromAddress . ">\r\n"
                . 'Reply-To: ' . $fromAddress . "\r\n"
                . 'MIME-Version: 1.0' . "\r\n"
                . 'Content-Type: text/plain; charset=UTF-8';
            return @mail($to, $subject, $bodyText, $headers);
        }

        if (!empty($smtpErrors)) {
            mail_smtp_log_failure('smtp-all', implode(' || ', $smtpErrors));
        }

        return false;
    } catch (\Throwable $e) {
        mail_smtp_log_failure('mail', $e->getMessage());
        return false;
    }
}

function generate_verification_otp(): string
{
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function verification_code_body(string $name, string $otp): string
{
    $safeName = trim($name) !== '' ? trim($name) : 'there';
    return implode("\n", [
        'Hi ' . $safeName . ',',
        '',
        'Your email verification code is: ' . $otp,
        '',
        'This code expires in 10 minutes.',
        'If you did not request this, you can ignore this message.',
        '',
        'Thanks,',
        mail_from_name(),
    ]);
}

function send_verification_code_mail(string $email, string $name, string $otp): bool
{
    // Themed HTML (with a big code display) + plaintext fallback.
    if (function_exists('email_verification_code')) {
        return queue_themed_mail('verification', $email, email_verification_code($name, $otp));
    }
    $subject = 'Verify your email address';
    $bodyText = verification_code_body($name, $otp);
    if (mail_queue_enqueue('verification', $email, $subject, $bodyText)) {
        return true;
    }
    return send_mail_message($email, $subject, $bodyText);
}

function issue_email_verification_otp(int $userId, string $email, string $name): bool
{
    $otp = generate_verification_otp();
    $expiry = date('Y-m-d H:i:s', time() + 600);
    $stmt = db()->prepare(
        'UPDATE users
         SET email_verification_otp_hash = ?,
             email_verification_otp_expires_at = ?,
             email_verification_otp_sent_at = NOW(),
             email_verification_otp_attempts = 0
         WHERE id = ?'
    );
    $stmt->execute([password_hash($otp, PASSWORD_DEFAULT), $expiry, $userId]);

    return send_verification_code_mail($email, $name, $otp);
}

/* ---- Password reset (forgot password) ---- */

/** Create the password_resets table on first use (self-healing schema). */
function password_reset_ensure_schema(): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    db()->exec(
        "CREATE TABLE IF NOT EXISTS password_resets (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_password_resets_token (token_hash),
            INDEX idx_password_resets_user (user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready = true;
}

/** Absolute link the user opens to choose a new password. */
function password_reset_link(string $token): string
{
    return storefront_public_base_url() . '/reset-password?token=' . rawurlencode($token);
}

function password_reset_email_body(string $name, string $link): string
{
    $safeName = trim($name) !== '' ? trim($name) : 'there';
    return implode("\n", [
        'Hi ' . $safeName . ',',
        '',
        'We received a request to reset the password for your account.',
        'Open the link below to choose a new password:',
        '',
        $link,
        '',
        'This link expires in 60 minutes and can be used only once.',
        'If you did not request this, you can safely ignore this message — your password will not change.',
        '',
        'Thanks,',
        mail_from_name(),
    ]);
}

/**
 * Issue a single-use reset token for a user, store its SHA-256 hash, and email
 * the reset link. Returns true when the mail was queued/sent.
 */
function create_password_reset(array $user): bool
{
    password_reset_ensure_schema();

    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);

    // Invalidate any still-pending tokens for this user, then store the new one.
    // Expiry is computed with MySQL's own clock (NOW() + INTERVAL) so it always
    // matches the NOW() comparison in consume_password_reset — a PHP-computed
    // timestamp would break whenever the PHP and MySQL timezones differ.
    $pdo = db();
    $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')
        ->execute([(int) $user['id']]);
    $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL 60 MINUTE)')
        ->execute([(int) $user['id'], $tokenHash]);

    $link = password_reset_link($token);
    $built = email_password_reset((string) ($user['full_name'] ?? ''), $link);
    return queue_themed_mail('password_reset', (string) $user['email'], $built);
}

/**
 * Validate a reset token and, if good, return the matching users row.
 * Marks the token used so it cannot be replayed. Returns null when the token is
 * unknown, already used, or expired.
 */
/**
 * Check whether a reset token is currently usable (exists, unused, not expired)
 * WITHOUT consuming it. Used by the reset page to decide whether to show the
 * form or an "invalid / already used" message on load.
 */
function password_reset_token_valid(string $token): bool
{
    if (trim($token) === '') {
        return false;
    }
    password_reset_ensure_schema();
    $stmt = db()->prepare(
        'SELECT 1 FROM password_resets
         WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
         LIMIT 1'
    );
    $stmt->execute([hash('sha256', $token)]);
    return (bool) $stmt->fetchColumn();
}

function consume_password_reset(string $token): ?array
{
    password_reset_ensure_schema();

    $tokenHash = hash('sha256', $token);
    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT id, user_id FROM password_resets
         WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW()
         LIMIT 1'
    );
    $stmt->execute([$tokenHash]);
    $reset = $stmt->fetch();
    if (!$reset) {
        return null;
    }

    $userStmt = $pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
    $userStmt->execute([(int) $reset['user_id']]);
    $user = $userStmt->fetch();
    if (!$user) {
        return null;
    }

    $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = ?')
        ->execute([(int) $reset['id']]);

    return $user;
}

/**
 * Recipients for team notifications: every admin account in the database plus
 * the optional NOTIFY_EMAIL from .env. De-duplicated (case-insensitive).
 */
function notify_recipients(): array
{
    $emails = [];

    $notify = trim((string) env('NOTIFY_EMAIL', ''));
    if ($notify !== '') {
        $emails[] = $notify;
    }

    try {
        $rows = db()->query(
            "SELECT email FROM users
             WHERE role IN ('admin','super_admin') AND email IS NOT NULL AND email <> ''"
        )->fetchAll();
        foreach ($rows as $row) {
            $emails[] = (string) $row['email'];
        }
    } catch (\Throwable $e) {
        // If the query fails, fall back to just NOTIFY_EMAIL.
    }

    $seen = [];
    $out = [];
    foreach ($emails as $email) {
        $key = strtolower(trim($email));
        if ($key === '' || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = trim($email);
    }
    return $out;
}

/**
 * Fire-and-forget email notification to the team (all admin accounts + NOTIFY_EMAIL).
 * No-op unless MAIL_ENABLED=true and at least one recipient exists.
 * Always non-fatal — a mail failure must never break the API request.
 */
function notify(string $subject, string $bodyText): void
{
    if (!filter_var(env('MAIL_ENABLED', 'false'), FILTER_VALIDATE_BOOLEAN)) {
        return;
    }
    $recipients = notify_recipients();
    if ($recipients === []) {
        return;
    }
    try {
        $built = email_admin_notification($subject, $bodyText);
        foreach ($recipients as $to) {
            queue_themed_mail('notification', $to, $built);
        }
    } catch (\Throwable $e) {
        // swallow — notifications are best-effort
    }
}

// Guarded require: a missing mail_templates.php (e.g. a partial deploy) must not
// fatal every API request. Content endpoints keep working; only mail features
// (which need the email_* builders) would then surface a clean error.
if (is_file(__DIR__ . '/mail_templates.php')) {
    require_once __DIR__ . '/mail_templates.php';
}

/**
 * Queue (with inline-drain fallback) a branded email built by one of the
 * email_* builders in mail_templates.php. $built = ['subject','html','text'].
 */
function queue_themed_mail(string $kind, string $to, array $built, array $attachments = []): bool
{
    $subject = (string) ($built['subject'] ?? '');
    $text = (string) ($built['text'] ?? '');
    $html = (string) ($built['html'] ?? '');
    // Embed the brand logo inline (cid:fc-logo) so it renders without a public URL.
    if (str_contains($html, 'cid:' . EMAIL_LOGO_CID)) {
        $logo = email_inline_logo();
        if ($logo !== null) {
            array_unshift($attachments, $logo);
        }
    }
    if (mail_queue_enqueue($kind, $to, $subject, $text, $html, $attachments)) {
        return true;
    }
    return send_mail_message($to, $subject, $text, $html !== '' ? $html : null, $attachments);
}



/* ============================================================
   Research Workspace — the "Youth Community Impact Fellow" tool.
   A Fellow (role 'fellow') collects research into one flexible table
   (research_entries) across 5 categories; admins review/approve, push
   verified school contacts into new_school_schools, and export to CSV.
   ============================================================ */

/** The five research categories the Fellow works across. */
function research_categories(): array
{
    return ['school_contact', 'partner_prospect', 'funder', 'content_creator', 'research_note'];
}

/** Self-healing schema for the research workspace (see business_ensure_schema pattern). */
function research_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS research_entries (
        id INT AUTO_INCREMENT PRIMARY KEY,
        fellow_user_id INT NOT NULL,
        assignment_id INT DEFAULT NULL,
        category VARCHAR(24) NOT NULL,
        title VARCHAR(200) NOT NULL,
        organization VARCHAR(200) DEFAULT NULL,
        contact_name VARCHAR(160) DEFAULT NULL,
        email VARCHAR(200) DEFAULT NULL,
        phone VARCHAR(60) DEFAULT NULL,
        website VARCHAR(300) DEFAULT NULL,
        location VARCHAR(160) DEFAULT NULL,
        source_url VARCHAR(500) DEFAULT NULL,
        notes TEXT DEFAULT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'submitted',
        admin_note TEXT DEFAULT NULL,
        pushed_school_id INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_research_fellow (fellow_user_id),
        INDEX idx_research_cat (category),
        INDEX idx_research_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // School-verification columns: the master school list carries far more than a
    // generic research entry (DBN, borough, grades, outreach state) and records
    // HOW each record was verified, which is the audit trail the program needs.
    foreach ([
        'dbn' => 'VARCHAR(20) DEFAULT NULL',
        'region' => 'VARCHAR(60) DEFAULT NULL',
        'priority' => "VARCHAR(20) DEFAULT NULL",
        'school_type' => 'VARCHAR(80) DEFAULT NULL',
        'grades' => 'VARCHAR(40) DEFAULT NULL',
        'neighborhood' => 'VARCHAR(120) DEFAULT NULL',
        'address' => 'VARCHAR(255) DEFAULT NULL',
        'zip' => 'VARCHAR(20) DEFAULT NULL',
        'county' => 'VARCHAR(60) DEFAULT NULL',
        'district' => 'VARCHAR(120) DEFAULT NULL',
        'parent_contact' => 'VARCHAR(255) DEFAULT NULL',
        'verify_method' => 'VARCHAR(30) DEFAULT NULL',
        'verified_on' => 'DATE DEFAULT NULL',
        'outreach_status' => "VARCHAR(24) NOT NULL DEFAULT 'not_contacted'",
        'invited_at' => 'TIMESTAMP NULL DEFAULT NULL',
        'name_key' => 'VARCHAR(200) DEFAULT NULL',
        'source_file' => 'VARCHAR(160) DEFAULT NULL',
    ] as $col => $ddl) {
        try {
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'research_entries' AND COLUMN_NAME = " . $pdo->quote($col))->fetchColumn();
            if ((int) $has === 0) $pdo->exec("ALTER TABLE research_entries ADD COLUMN `$col` $ddl");
        } catch (Throwable $e) { if (app_debug()) error_log("research_entries $col: " . $e->getMessage()); }
    }
    // Duplicate detection reads these two constantly.
    foreach (['idx_research_namekey' => '(name_key)', 'idx_research_dbn' => '(dbn)'] as $idx => $cols) {
        try {
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'research_entries' AND INDEX_NAME = " . $pdo->quote($idx))->fetchColumn();
            if ((int) $has === 0) $pdo->exec("ALTER TABLE research_entries ADD INDEX $idx $cols");
        } catch (Throwable $e) { if (app_debug()) error_log("research_entries $idx: " . $e->getMessage()); }
    }
    $ready = true;
}

/** How a Fellow confirmed a record — the program has to be able to trust it. */
const SCHOOL_VERIFY_METHODS = ['phone_call', 'online_research', 'official_website', 'email_reply', 'in_person', 'other'];
/** Where an invitation to join the challenge has got to. */
const SCHOOL_OUTREACH_STATUSES = ['not_contacted', 'invited', 'responded', 'registered', 'declined', 'unreachable'];

/** Fold a school name to a comparison key. Only articles and punctuation are
 *  dropped: level words must survive, because "Baldwin Middle School" and
 *  "Baldwin Senior High School" are two different schools and merging them
 *  would silently delete one from the outreach list. Precision over recall —
 *  a missed loose duplicate is visible and fixable, a wrong merge is not. */
function school_name_key(string $name): string
{
    $s = mb_strtolower(school_fix_text($name));
    $s = str_replace(['–', '—', '’', '‘', '“', '”'], ['-', '-', "'", "'", '"', '"'], $s);
    $s = preg_replace('/^\s*(the|a|an)\s+/u', '', $s) ?? $s;
    $s = preg_replace('/[^a-z0-9]+/u', '', $s) ?? $s;
    return mb_substr($s, 0, 200);
}

/** Repair the mojibake the exported sheet is riddled with: UTF-8 punctuation
 *  read as Windows-1252 turns "9–12" into "9â€“12". strtr matches the longest
 *  key first, so the three-byte sequences are handled before the stray bytes. */
function school_fix_text(string $s): string
{
    return trim(strtr($s, [
        "\u{FEFF}" => '',
        'â€“' => '–', 'â€”' => '—', 'â€˜' => '‘', 'â€™' => '’',
        'â€œ' => '“', 'â€' => '”', 'â€¦' => '…', 'â€¢' => '•',
        'Â ' => ' ', 'Â' => '',
    ]));
}

/** Does a school already exist for this Fellow? Matches on DBN first (exact,
 *  authoritative) then on the folded name within the same region. */
function school_find_duplicate(int $fellowId, string $name, string $dbn = '', string $region = '', bool $fuzzy = false): ?array
{
    research_ensure_schema();
    $dbn = trim($dbn);
    if ($dbn !== '') {
        $s = db()->prepare("SELECT id, title, region, status FROM research_entries WHERE category = 'school_contact' AND fellow_user_id = ? AND dbn = ? LIMIT 1");
        $s->execute([$fellowId, $dbn]);
        $r = $s->fetch();
        if ($r) return $r + ['matched_on' => 'DBN ' . $dbn];
    }
    $key = school_name_key($name);
    if ($key === '') return null;
    $sql = "SELECT id, title, region, status FROM research_entries WHERE category = 'school_contact' AND fellow_user_id = ? AND name_key = ?";
    $args = [$fellowId, $key];
    if (trim($region) !== '') { $sql .= ' AND (region = ? OR region IS NULL)'; $args[] = trim($region); }
    $s = db()->prepare($sql . ' LIMIT 1');
    $s->execute($args);
    $r = $s->fetch();
    if ($r) return $r + ['matched_on' => 'the same name'];
    /* A human typing a school by hand gets one extra, looser check: names that
       merely contain each other. Import never does this — it would risk merging
       two real schools — but a warning a person can overrule is safe. */
    if ($fuzzy && mb_strlen(trim($name)) >= 6) {
        $s = db()->prepare("SELECT id, title, region, status FROM research_entries
            WHERE category = 'school_contact' AND fellow_user_id = ? AND (title LIKE ? OR ? LIKE CONCAT('%', title, '%')) LIMIT 1");
        $s->execute([$fellowId, '%' . trim($name) . '%', trim($name)]);
        $r = $s->fetch();
        if ($r) return $r + ['matched_on' => 'a very similar name'];
    }
    return null;
}

/** Header aliases so the client's export imports without hand-editing it. */
const SCHOOL_CSV_MAP = [
    'school name' => 'title', 'dbn / school id' => 'dbn', 'dbn' => 'dbn', 'school id' => 'dbn',
    'region' => 'region', 'priority' => 'priority', 'school type' => 'school_type', 'grades' => 'grades',
    'neighborhood / area' => 'neighborhood', 'neighborhood' => 'neighborhood',
    'address' => 'address', 'zip' => 'zip', 'main phone' => 'phone', 'phone' => 'phone',
    'official website' => 'website', 'website' => 'website',
    'school leader / principal' => 'contact_name', 'principal' => 'contact_name',
    'parent coordinator / contact' => 'parent_contact', 'parent / outreach contact' => 'parent_contact',
    'general email' => 'email', 'email' => 'email',
    'best outreach contact' => 'organization',
    'verification source' => 'source_url', 'date verified' => 'verified_on',
    'status' => 'status', 'verification status' => 'status', 'outreach status' => 'outreach_status',
    'notes' => 'notes', 'county' => 'county', 'district' => 'district', 'source file' => 'source_file',
];

/** Import the master school list. Every row is deduplicated before insert, and
 *  the caller is told exactly what was skipped and why — a silent skip on a
 *  650-row import is indistinguishable from a bug. */
function school_list_import(int $fellowId, array $rows): array
{
    research_ensure_schema();
    if ($fellowId <= 0) json(['error' => 'A Fellow account is required.'], 422);
    if (count($rows) > 3000) json(['error' => 'Please import at most 3000 rows at a time.'], 422);

    $cap = static function ($v, int $n): ?string {
        $t = mb_substr(school_fix_text((string) $v), 0, $n);
        return $t === '' ? null : $t;
    };
    $ins = db()->prepare(
        "INSERT INTO research_entries (fellow_user_id, category, title, name_key, dbn, region, priority, school_type,
            grades, neighborhood, address, zip, phone, website, contact_name, parent_contact, email, organization,
            county, district, source_url, notes, source_file, status, outreach_status, verified_on)
         VALUES (?, 'school_contact', ?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
    );
    $imported = 0; $skipped = []; $seen = [];
    foreach ($rows as $raw) {
        if (!is_array($raw)) continue;
        // Rows may arrive already mapped, or keyed by the sheet's own headers —
        // translate here so the column names live in exactly one place.
        $r = $raw;
        if (!isset($raw['title'])) {
            $r = [];
            foreach ($raw as $h => $v) {
                $key = mb_strtolower(trim(school_fix_text((string) $h)));
                $target = SCHOOL_CSV_MAP[$key] ?? null;
                if ($target !== null && ($r[$target] ?? '') === '') $r[$target] = $v;
            }
        }
        $title = mb_substr(school_fix_text((string) ($r['title'] ?? '')), 0, 200);
        if ($title === '') continue; // blank line in the sheet
        $dbn = (string) ($cap($r['dbn'] ?? '', 20) ?? '');
        $region = (string) ($cap($r['region'] ?? '', 60) ?? '');
        $key = school_name_key($title);
        // Guard within this batch too — the sheet itself repeats schools.
        $batchKey = $dbn !== '' ? 'd:' . $dbn : 'n:' . $key . '|' . mb_strtolower($region);
        if (isset($seen[$batchKey])) { $skipped[] = ['name' => $title, 'why' => 'appears twice in this file']; continue; }
        $seen[$batchKey] = true;
        $dup = school_find_duplicate($fellowId, $title, $dbn, $region);
        if ($dup) { $skipped[] = ['name' => $title, 'why' => 'already in your list (matched on ' . $dup['matched_on'] . ')']; continue; }

        // The sheet uses two different status words; map both onto ours.
        $rawStatus = mb_strtolower(school_fix_text((string) ($r['status'] ?? '')));
        $status = str_contains($rawStatus, 'verified') && !str_contains($rawStatus, 'partially') ? 'verified' : 'submitted';
        $rawOut = mb_strtolower(school_fix_text((string) ($r['outreach_status'] ?? '')));
        $out = str_contains($rawOut, 'registered') ? 'registered'
            : (str_contains($rawOut, 'responded') ? 'responded'
            : (str_contains($rawOut, 'invited') || str_contains($rawOut, 'contacted') && !str_contains($rawOut, 'not ') ? 'invited' : 'not_contacted'));
        $vOn = trim((string) ($r['verified_on'] ?? ''));
        $vOn = preg_match('/^\d{4}-\d{2}-\d{2}$/', $vOn) === 1 ? $vOn : null;

        $ins->execute([
            $fellowId, $title, $key, $dbn ?: null, $region ?: null,
            $cap($r['priority'] ?? '', 20), $cap($r['school_type'] ?? '', 80), $cap($r['grades'] ?? '', 40),
            $cap($r['neighborhood'] ?? '', 120), $cap($r['address'] ?? '', 255), $cap($r['zip'] ?? '', 20),
            $cap($r['phone'] ?? '', 60), $cap($r['website'] ?? '', 300), $cap($r['contact_name'] ?? '', 160),
            $cap($r['parent_contact'] ?? '', 255), $cap($r['email'] ?? '', 200), $cap($r['organization'] ?? '', 200),
            $cap($r['county'] ?? '', 60), $cap($r['district'] ?? '', 120), $cap($r['source_url'] ?? '', 500),
            $cap($r['notes'] ?? '', 5000), $cap($r['source_file'] ?? '', 160), $status, $out, $vOn,
        ]);
        $imported++;
    }
    return ['imported' => $imported, 'skipped' => count($skipped), 'skipped_rows' => array_slice($skipped, 0, 100)];
}

/** Server-side filtered, paged school list — 650+ rows must never all be sent
 *  to the browser just so it can filter them there. */
function school_list_query(int $fellowId, array $f): array
{
    research_ensure_schema();
    $where = ["category = 'school_contact'", 'fellow_user_id = ?'];
    $args = [$fellowId];
    $add = static function (string $col, $val) use (&$where, &$args): void {
        if (trim((string) $val) !== '') { $where[] = "$col = ?"; $args[] = trim((string) $val); }
    };
    $add('region', $f['region'] ?? '');
    $add('priority', $f['priority'] ?? '');
    $add('school_type', $f['school_type'] ?? '');
    $add('outreach_status', $f['outreach_status'] ?? '');
    if (($f['status'] ?? '') !== '') {
        if ($f['status'] === 'unverified') $where[] = "status <> 'verified'";
        else { $where[] = 'status = ?'; $args[] = (string) $f['status']; }
    }
    // "Missing contact info" — the actual work queue for a Fellow.
    if (!empty($f['needs_info'])) $where[] = "(phone IS NULL OR phone = '' OR email IS NULL OR email = '' OR contact_name IS NULL OR contact_name = '')";
    $q = trim((string) ($f['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(title LIKE ? OR neighborhood LIKE ? OR district LIKE ? OR dbn LIKE ?)';
        $like = '%' . $q . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $w = implode(' AND ', $where);
    $total = (int) (static function () use ($w, $args) {
        $s = db()->prepare("SELECT COUNT(*) FROM research_entries WHERE $w");
        $s->execute($args);
        return $s->fetchColumn();
    })();
    $per = max(10, min(200, (int) ($f['per'] ?? 50)));
    $page = max(1, (int) ($f['page'] ?? 1));
    $s = db()->prepare("SELECT id, title, dbn, region, priority, school_type, grades, neighborhood, address, zip,
            phone, website, contact_name, parent_contact, email, county, district, source_url, notes,
            status, outreach_status, verify_method, verified_on, pushed_school_id
        FROM research_entries WHERE $w ORDER BY (status = 'verified'), region, title LIMIT $per OFFSET " . (($page - 1) * $per));
    $s->execute($args);
    return ['schools' => $s->fetchAll(), 'total' => $total, 'page' => $page, 'per' => $per];
}

/** Counts for the Fellow's progress strip and filter chips. */
function school_list_facets(int $fellowId): array
{
    research_ensure_schema();
    $one = static function (string $sql) use ($fellowId) {
        $s = db()->prepare($sql);
        $s->execute([$fellowId]);
        return $s->fetchAll();
    };
    $base = "FROM research_entries WHERE category = 'school_contact' AND fellow_user_id = ?";
    $tot = $one("SELECT COUNT(*) AS n $base");
    $ver = $one("SELECT COUNT(*) AS n $base AND status = 'verified'");
    $inv = $one("SELECT COUNT(*) AS n $base AND outreach_status <> 'not_contacted'");
    $reg = $one("SELECT COUNT(*) AS n $base AND outreach_status = 'registered'");
    return [
        'total' => (int) ($tot[0]['n'] ?? 0),
        'verified' => (int) ($ver[0]['n'] ?? 0),
        'contacted' => (int) ($inv[0]['n'] ?? 0),
        'registered' => (int) ($reg[0]['n'] ?? 0),
        'regions' => array_column($one("SELECT region, COUNT(*) AS n $base AND region IS NOT NULL AND region <> '' GROUP BY region ORDER BY region"), 'n', 'region'),
        'types' => array_column($one("SELECT school_type, COUNT(*) AS n $base AND school_type IS NOT NULL AND school_type <> '' GROUP BY school_type ORDER BY school_type"), 'n', 'school_type'),
        'priorities' => array_column($one("SELECT priority, COUNT(*) AS n $base AND priority IS NOT NULL AND priority <> '' GROUP BY priority ORDER BY priority"), 'n', 'priority'),
        'methods' => SCHOOL_VERIFY_METHODS,
        'outreach_statuses' => SCHOOL_OUTREACH_STATUSES,
    ];
}

/** Normalize one entry row for the API (ints/strings, unix ts). */
function research_row(array $r): array
{
    return [
        'id' => (int) $r['id'],
        'fellow_user_id' => (int) $r['fellow_user_id'],
        'assignment_id' => $r['assignment_id'] !== null ? (int) $r['assignment_id'] : null,
        'category' => (string) $r['category'],
        'title' => (string) $r['title'],
        'organization' => (string) ($r['organization'] ?? ''),
        'contact_name' => (string) ($r['contact_name'] ?? ''),
        'email' => (string) ($r['email'] ?? ''),
        'phone' => (string) ($r['phone'] ?? ''),
        'website' => (string) ($r['website'] ?? ''),
        'location' => (string) ($r['location'] ?? ''),
        'source_url' => (string) ($r['source_url'] ?? ''),
        'notes' => (string) ($r['notes'] ?? ''),
        'status' => (string) $r['status'],
        'admin_note' => (string) ($r['admin_note'] ?? ''),
        'pushed_school_id' => $r['pushed_school_id'] !== null ? (int) $r['pushed_school_id'] : null,
        'fellow_name' => (string) ($r['fellow_name'] ?? ''),
        'created_ts' => (int) ($r['created_ts'] ?? 0),
        'updated_ts' => (int) ($r['updated_ts'] ?? 0),
    ];
}

/** Pull the writable fields out of a request body, trimmed + length-capped. */
function research_fields_from_body(array $b): array
{
    $cap = static function (string $v, int $n): ?string {
        $t = mb_substr(trim($v), 0, $n);
        return $t === '' ? null : $t;
    };
    return [
        'title' => mb_substr(trim((string) field($b, 'title')), 0, 200),
        'organization' => $cap((string) field($b, 'organization'), 200),
        'contact_name' => $cap((string) field($b, 'contact_name'), 160),
        'email' => $cap((string) field($b, 'email'), 200),
        'phone' => $cap((string) field($b, 'phone'), 60),
        'website' => $cap((string) field($b, 'website'), 300),
        'location' => $cap((string) field($b, 'location'), 160),
        'source_url' => $cap((string) field($b, 'source_url'), 500),
        'notes' => $cap((string) field($b, 'notes'), 5000),
    ];
}

/** A Fellow's own entries, optionally filtered by category. */
function research_entries_for_fellow(int $userId, ?string $category = null): array
{
    research_ensure_schema();
    $sql = 'SELECT *, UNIX_TIMESTAMP(created_at) AS created_ts, UNIX_TIMESTAMP(updated_at) AS updated_ts
            FROM research_entries WHERE fellow_user_id = ?';
    $args = [$userId];
    if ($category !== null && in_array($category, research_categories(), true)) {
        $sql .= ' AND category = ?';
        $args[] = $category;
    }
    $sql .= ' ORDER BY created_at DESC';
    $s = db()->prepare($sql);
    $s->execute($args);
    return array_map('research_row', $s->fetchAll());
}

/** Per-category counts for a Fellow (for progress tiles). */
function research_counts_for_fellow(int $userId): array
{
    research_ensure_schema();
    $s = db()->prepare('SELECT category, COUNT(*) AS n FROM research_entries WHERE fellow_user_id = ? GROUP BY category');
    $s->execute([$userId]);
    $out = array_fill_keys(research_categories(), 0);
    foreach ($s->fetchAll() as $r) $out[(string) $r['category']] = (int) $r['n'];
    $out['total'] = array_sum($out);
    return $out;
}

/** Create a research entry owned by the given Fellow. Returns the new id. */
function research_entry_add(int $userId, string $category, array $f, ?int $assignmentId = null): int
{
    research_ensure_schema();
    if (!in_array($category, research_categories(), true)) json(['error' => 'Unknown research category.'], 422);
    if (($f['title'] ?? '') === '') json(['error' => 'A name/title is required.'], 422);
    db()->prepare(
        'INSERT INTO research_entries (fellow_user_id, assignment_id, category, title, organization, contact_name, email, phone, website, location, source_url, notes)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
    )->execute([
        $userId, $assignmentId, $category, $f['title'], $f['organization'], $f['contact_name'],
        $f['email'], $f['phone'], $f['website'], $f['location'], $f['source_url'], $f['notes'],
    ]);
    return (int) db()->lastInsertId();
}

/** Update a Fellow's own entry (content). Ownership enforced by fellow_user_id. */
function research_entry_update_own(int $id, int $userId, array $f): void
{
    research_ensure_schema();
    $chk = db()->prepare('SELECT 1 FROM research_entries WHERE id = ? AND fellow_user_id = ? LIMIT 1');
    $chk->execute([$id, $userId]);
    if (!$chk->fetchColumn()) json(['error' => 'Entry not found.'], 404);
    if (($f['title'] ?? '') === '') json(['error' => 'A name/title is required.'], 422);
    db()->prepare(
        'UPDATE research_entries SET title = ?, organization = ?, contact_name = ?, email = ?, phone = ?,
            website = ?, location = ?, source_url = ?, notes = ? WHERE id = ? AND fellow_user_id = ?'
    )->execute([
        $f['title'], $f['organization'], $f['contact_name'], $f['email'], $f['phone'],
        $f['website'], $f['location'], $f['source_url'], $f['notes'], $id, $userId,
    ]);
}

/** Delete a Fellow's own entry. */
function research_entry_delete_own(int $id, int $userId): void
{
    research_ensure_schema();
    db()->prepare('DELETE FROM research_entries WHERE id = ? AND fellow_user_id = ?')->execute([$id, $userId]);
}

/** Admin: all entries with optional filters + the fellow's display name. */
function research_all_for_admin(array $filters = []): array
{
    research_ensure_schema();
    $sql = 'SELECT r.*, u.full_name AS fellow_name, UNIX_TIMESTAMP(r.created_at) AS created_ts, UNIX_TIMESTAMP(r.updated_at) AS updated_ts
            FROM research_entries r LEFT JOIN users u ON u.id = r.fellow_user_id WHERE 1=1';
    $args = [];
    if (!empty($filters['category']) && in_array($filters['category'], research_categories(), true)) {
        $sql .= ' AND r.category = ?';
        $args[] = $filters['category'];
    }
    if (!empty($filters['status'])) { $sql .= ' AND r.status = ?'; $args[] = $filters['status']; }
    if (!empty($filters['fellow_user_id'])) { $sql .= ' AND r.fellow_user_id = ?'; $args[] = (int) $filters['fellow_user_id']; }
    $sql .= ' ORDER BY r.created_at DESC';
    $s = db()->prepare($sql);
    $s->execute($args);
    return array_map('research_row', $s->fetchAll());
}

/** Admin: set an entry's status + optional admin note. */
function research_entry_set_status(int $id, string $status, string $adminNote = ''): void
{
    research_ensure_schema();
    if (!in_array($status, ['submitted', 'verified', 'approved', 'rejected', 'duplicate'], true)) json(['error' => 'Invalid status.'], 422);
    db()->prepare('UPDATE research_entries SET status = ?, admin_note = ? WHERE id = ?')
        ->execute([$status, mb_substr($adminNote, 0, 2000) ?: null, $id]);
}

/** Admin: list of Fellow accounts (id, name, email). */
function research_fellows(): array
{
    roles_ensure_enum();
    $rows = db()->query("SELECT id, full_name, email FROM users WHERE role = 'fellow' ORDER BY full_name")->fetchAll();
    return array_map(static function (array $r): array {
        return ['id' => (int) $r['id'], 'full_name' => (string) $r['full_name'], 'email' => (string) $r['email']];
    }, $rows);
}

/**
 * Admin: push a verified school_contact entry into new_school_schools as an
 * unclaimed TrendCatch EDU school (mirrors POST admin/new-school/school/create).
 */
function research_push_school(int $id): array
{
    research_ensure_schema();
    $s = db()->prepare('SELECT * FROM research_entries WHERE id = ? LIMIT 1');
    $s->execute([$id]);
    $e = $s->fetch();
    if (!$e) json(['error' => 'Entry not found.'], 404);
    if ((string) $e['category'] !== 'school_contact') json(['error' => 'Only school-contact entries can be pushed to Schools.'], 422);
    if (!empty($e['pushed_school_id'])) json(['error' => 'This entry has already been pushed to Schools.'], 409);

    $schoolName = trim((string) $e['title']);
    if ($schoolName === '') json(['error' => 'This entry has no school name.'], 422);
    $email = trim((string) ($e['email'] ?? ''));
    $website = trim((string) ($e['website'] ?? ''));

    $school = new_school_find_or_create_edu_school($schoolName, $email, $website);
    if (!$school) json(['error' => 'Could not create the school.'], 422);
    if ((int) ($school['user_id'] ?? 0) > 0 || (string) ($school['claim_status'] ?? '') === 'claimed') {
        json(['error' => 'That school already has a principal and cannot be overwritten.'], 409);
    }

    $principal = trim((string) ($e['contact_name'] ?? '')) ?: (string) ($school['principal_name'] ?? '');
    $district = trim((string) ($e['location'] ?? '')) ?: (string) ($school['school_district'] ?? '');
    $phone = trim((string) ($e['phone'] ?? '')) ?: (string) ($school['main_phone'] ?? '');
    $adminEmail = $email ?: (string) ($school['administrator_email'] ?? '');
    $website = $website ?: (string) ($school['school_website'] ?? '');

    db()->prepare(
        'UPDATE new_school_schools
         SET school_district = ?, main_phone = ?, principal_name = ?, administrator_name = ?,
             administrator_email = ?, school_website = ?, status = "approved",
             origin = "trendcatch_edu", claim_status = "unclaimed", user_id = NULL, updated_at = NOW()
         WHERE id = ?'
    )->execute([$district, $phone, $principal, $principal, $adminEmail, $website, (int) $school['id']]);

    db()->prepare('UPDATE research_entries SET status = "approved", pushed_school_id = ? WHERE id = ?')
        ->execute([(int) $school['id'], $id]);

    return ['school_id' => (int) $school['id'], 'school_name' => $schoolName];
}

/**
 * Bulk-import research rows from an uploaded sheet (CSV/Excel parsed client-side
 * into JSON). Each row is an assoc array of our field keys. Rows without a title
 * are skipped. Capped at 2000 rows per import. Returns the number inserted.
 */
function research_bulk_import(int $fellowUserId, string $category, array $rows): int
{
    research_ensure_schema();
    if (!in_array($category, research_categories(), true)) json(['error' => 'Unknown research category.'], 422);
    if ($fellowUserId <= 0) json(['error' => 'A Fellow account is required.'], 422);
    if (count($rows) > 2000) json(['error' => 'Please import at most 2000 rows at a time.'], 422);

    $cap = static function ($v, int $n): ?string {
        $t = mb_substr(trim((string) $v), 0, $n);
        return $t === '' ? null : $t;
    };
    $stmt = db()->prepare(
        'INSERT INTO research_entries (fellow_user_id, category, title, organization, contact_name, email, phone, website, location, source_url, notes)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)'
    );
    $n = 0;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $title = mb_substr(trim((string) ($r['title'] ?? '')), 0, 200);
        if ($title === '') continue; // skip blank rows
        $stmt->execute([
            $fellowUserId, $category, $title,
            $cap($r['organization'] ?? '', 200), $cap($r['contact_name'] ?? '', 160),
            $cap($r['email'] ?? '', 200), $cap($r['phone'] ?? '', 60), $cap($r['website'] ?? '', 300),
            $cap($r['location'] ?? '', 160), $cap($r['source_url'] ?? '', 500), $cap($r['notes'] ?? '', 5000),
        ]);
        $n++;
    }
    return $n;
}

/* ==================== Blog engagement: reads, dwell time, "Good Read" ====================
 * Three questions the blog could not answer: how many people opened an article,
 * how long they actually stayed, and whether they liked it. Everything is keyed
 * on a random visitor id the browser keeps in localStorage - hashed before it is
 * stored - so no account is needed and nothing identifying is kept.
 */

/** One-way, per-install key so a stored hash cannot be matched back to a device. */
function post_visitor_hash(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || strlen($raw) > 128) return '';
    return hash_hmac('sha256', $raw, (string) env('APP_KEY', 'fc-blog-salt'));
}

function post_engagement_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS post_reads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            post_id INT NOT NULL,
            visitor_hash CHAR(64) NOT NULL,
            seconds INT NOT NULL DEFAULT 0,
            reached_end TINYINT(1) NOT NULL DEFAULT 0,
            referrer VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_reads_post (post_id, created_at),
            INDEX idx_reads_visitor (post_id, visitor_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        db()->exec("CREATE TABLE IF NOT EXISTS post_likes (
            post_id INT NOT NULL,
            visitor_hash CHAR(64) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (post_id, visitor_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { if (app_debug()) error_log('post_engagement_ensure_schema: ' . $e->getMessage()); }
    $ready = true;
}

/** Open a read and return its id, so later time reports update THAT row rather
 *  than inflating the count every few seconds. */
function post_read_open(int $postId, string $visitor, string $referrer = ''): int
{
    post_engagement_ensure_schema();
    $h = post_visitor_hash($visitor);
    if ($h === '') return 0;
    $s = db()->prepare('INSERT INTO post_reads (post_id, visitor_hash, referrer) VALUES (?,?,?)');
    $s->execute([$postId, $h, mb_substr(trim($referrer), 0, 255) ?: null]);
    return (int) db()->lastInsertId();
}

/** Report time spent. Only ever raises the figure, and is capped: a tab left
 *  open overnight is not a two-hour read. */
function post_read_report(int $readId, int $postId, string $visitor, int $seconds, bool $reachedEnd): void
{
    post_engagement_ensure_schema();
    $h = post_visitor_hash($visitor);
    if ($h === '' || $readId <= 0) return;
    $seconds = max(0, min(3600, $seconds));
    db()->prepare('UPDATE post_reads SET seconds = GREATEST(seconds, ?), reached_end = GREATEST(reached_end, ?)
        WHERE id = ? AND post_id = ? AND visitor_hash = ?')
        ->execute([$seconds, $reachedEnd ? 1 : 0, $readId, $postId, $h]);
}

/** Toggle a "Good Read". Returns the new state and the count. */
function post_like_toggle(int $postId, string $visitor): array
{
    post_engagement_ensure_schema();
    $h = post_visitor_hash($visitor);
    if ($h === '') json(['error' => 'Could not register that.'], 422);
    // The article has to exist. Without this an id typed into the console
    // leaves a like against nothing, and post_likes slowly fills with rows
    // that can never be counted or cleared.
    $ex = db()->prepare('SELECT 1 FROM posts WHERE id = ? LIMIT 1');
    $ex->execute([$postId]);
    if (!$ex->fetchColumn()) json(['error' => 'That article no longer exists.'], 404);
    $chk = db()->prepare('SELECT 1 FROM post_likes WHERE post_id = ? AND visitor_hash = ? LIMIT 1');
    $chk->execute([$postId, $h]);
    if ($chk->fetchColumn()) {
        db()->prepare('DELETE FROM post_likes WHERE post_id = ? AND visitor_hash = ?')->execute([$postId, $h]);
        $liked = false;
    } else {
        db()->prepare('INSERT IGNORE INTO post_likes (post_id, visitor_hash) VALUES (?,?)')->execute([$postId, $h]);
        $liked = true;
    }
    return ['liked' => $liked, 'likes' => post_like_count($postId)];
}

function post_like_count(int $postId): int
{
    post_engagement_ensure_schema();
    $s = db()->prepare('SELECT COUNT(*) FROM post_likes WHERE post_id = ?');
    $s->execute([$postId]);
    return (int) $s->fetchColumn();
}

/** Public counters for one article, plus whether THIS visitor already liked it. */
function post_engagement_for(int $postId, string $visitor = ''): array
{
    post_engagement_ensure_schema();
    $h = post_visitor_hash($visitor);
    $liked = false;
    if ($h !== '') {
        $s = db()->prepare('SELECT 1 FROM post_likes WHERE post_id = ? AND visitor_hash = ? LIMIT 1');
        $s->execute([$postId, $h]);
        $liked = (bool) $s->fetchColumn();
    }
    $v = db()->prepare('SELECT COUNT(*) AS `reads`, COUNT(DISTINCT visitor_hash) AS readers FROM post_reads WHERE post_id = ?');
    $v->execute([$postId]);
    $r = $v->fetch() ?: [];
    return [
        'likes' => post_like_count($postId),
        'liked' => $liked,
        'reads' => (int) ($r['reads'] ?? 0),
        'readers' => (int) ($r['readers'] ?? 0),
    ];
}

/** Admin: per-article opens, real reads, unique readers, dwell time, finish rate
 *  and likes. Anything under 3 seconds is a bounce, not a read. */
function post_engagement_report(): array
{
    post_engagement_ensure_schema();
    return db()->query("SELECT p.id, p.title, p.category, p.published_at,
            (SELECT COUNT(*) FROM post_reads r WHERE r.post_id = p.id) AS opens,
            (SELECT COUNT(*) FROM post_reads r WHERE r.post_id = p.id AND r.seconds >= 3) AS `reads`,
            (SELECT COUNT(DISTINCT r.visitor_hash) FROM post_reads r WHERE r.post_id = p.id) AS readers,
            (SELECT COALESCE(ROUND(AVG(r.seconds)),0) FROM post_reads r WHERE r.post_id = p.id AND r.seconds >= 3) AS avg_seconds,
            (SELECT COALESCE(MAX(r.seconds),0) FROM post_reads r WHERE r.post_id = p.id) AS max_seconds,
            (SELECT COUNT(*) FROM post_reads r WHERE r.post_id = p.id AND r.reached_end = 1) AS finished,
            (SELECT COUNT(*) FROM post_likes l WHERE l.post_id = p.id) AS likes
        FROM posts p ORDER BY opens DESC, p.published_at DESC")->fetchAll();
}


/** Day-by-day opens, reads and good reads over the last N days, with every day
 *  present (including the quiet ones) so a chart does not lie by skipping gaps. */
function post_engagement_trend(int $days = 30): array
{
    post_engagement_ensure_schema();
    $days = max(7, min(90, $days));
    $since = date('Y-m-d', strtotime("-" . ($days - 1) . " days"));

    $reads = db()->prepare("SELECT DATE(created_at) d, COUNT(*) opens,
            SUM(seconds >= 3) reads_n, COALESCE(ROUND(AVG(NULLIF(seconds,0))),0) avg_seconds
        FROM post_reads WHERE created_at >= ? GROUP BY d");
    $reads->execute([$since . ' 00:00:00']);
    $byDay = [];
    foreach ($reads->fetchAll() as $r) $byDay[(string) $r['d']] = $r;

    $likes = db()->prepare("SELECT DATE(created_at) d, COUNT(*) n FROM post_likes WHERE created_at >= ? GROUP BY d");
    $likes->execute([$since . ' 00:00:00']);
    $likeDay = [];
    foreach ($likes->fetchAll() as $r) $likeDay[(string) $r['d']] = (int) $r['n'];

    $out = [];
    for ($i = 0; $i < $days; $i++) {
        $d = date('Y-m-d', strtotime("$since +$i days"));
        $row = $byDay[$d] ?? null;
        $out[] = [
            'date' => $d,
            'opens' => (int) ($row['opens'] ?? 0),
            'reads' => (int) ($row['reads_n'] ?? 0),
            'avg_seconds' => (int) ($row['avg_seconds'] ?? 0),
            'likes' => $likeDay[$d] ?? 0,
        ];
    }
    return $out;
}
/** Which channel a share was started from, so "how do people find it" has an
 *  answer. Counted per article per channel; the click is all we can observe —
 *  whether the person completed the share happens outside our page. */
function post_shares_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        db()->exec("CREATE TABLE IF NOT EXISTS post_shares (
            post_id INT NOT NULL,
            channel VARCHAR(20) NOT NULL,
            clicks INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (post_id, channel)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { if (app_debug()) error_log('post_shares_ensure_schema: ' . $e->getMessage()); }
    $ready = true;
}

const POST_SHARE_CHANNELS = ['whatsapp', 'sms', 'x', 'facebook', 'linkedin', 'email', 'copy', 'native'];

function post_share_record(int $postId, string $channel): void
{
    post_shares_ensure_schema();
    if (!in_array($channel, POST_SHARE_CHANNELS, true)) return;
    db()->prepare('INSERT INTO post_shares (post_id, channel, clicks) VALUES (?,?,1)
        ON DUPLICATE KEY UPDATE clicks = clicks + 1')->execute([$postId, $channel]);
}

/** Share clicks per channel for one article, plus the total. */
function post_shares_for(int $postId): array
{
    post_shares_ensure_schema();
    $s = db()->prepare('SELECT channel, clicks FROM post_shares WHERE post_id = ? ORDER BY clicks DESC');
    $s->execute([$postId]);
    $rows = $s->fetchAll();
    return ['total' => array_sum(array_column($rows, 'clicks')), 'by_channel' => $rows];
}

/* =====================================================================
   CAREERS — the public job board
   ---------------------------------------------------------------------
   Separate from the two student-facing systems on purpose. A business
   internship offer (business_requests) goes to one named child and runs
   through parent consent; a sponsor job (sponsor_jobs) is shown only
   inside the student dashboard with an age floor. This board is public,
   anyone can read it, and applying needs a login and an adult age.
   Keeping it in its own tables means none of the child-safety gating on
   the other two can be loosened by accident from here.

   Admin posts go live straight away. A sponsor or business post waits
   for admin approval, because their name appears on the site once it is
   published.
   ===================================================================== */

const CAREERS_MIN_AGE = 18;
const CAREER_EMPLOYMENT_TYPES = ['full_time', 'part_time', 'contract', 'internship', 'volunteer', 'freelance'];
const CAREER_WORK_MODES = ['onsite', 'remote', 'hybrid'];
const CAREER_JOB_STATUSES = ['pending', 'approved', 'declined', 'closed'];
const CAREER_APP_STATUSES = ['submitted', 'shortlisted', 'accepted', 'declined', 'withdrawn'];
const CAREER_POSTER_ROLES = ['admin', 'super_admin', 'sponsor', 'business'];

function careers_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS career_jobs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            posted_by_user_id INT DEFAULT NULL,
            poster_role VARCHAR(20) NOT NULL DEFAULT 'admin',
            org_name VARCHAR(160) NOT NULL,
            title VARCHAR(180) NOT NULL,
            employment_type VARCHAR(20) NOT NULL DEFAULT 'full_time',
            work_mode VARCHAR(10) NOT NULL DEFAULT 'onsite',
            location VARCHAR(160) DEFAULT NULL,
            compensation VARCHAR(120) DEFAULT NULL,
            summary VARCHAR(400) DEFAULT NULL,
            description TEXT DEFAULT NULL,
            responsibilities TEXT DEFAULT NULL,
            requirements TEXT DEFAULT NULL,
            skills VARCHAR(400) DEFAULT NULL,
            min_age TINYINT NOT NULL DEFAULT 18,
            questions TEXT DEFAULT NULL,
            apply_deadline DATE NULL DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            decline_reason VARCHAR(400) DEFAULT NULL,
            reviewed_by_user_id INT DEFAULT NULL,
            reviewed_at TIMESTAMP NULL DEFAULT NULL,
            views INT NOT NULL DEFAULT 0,
            was_approved TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_career_status (status, created_at),
            INDEX idx_career_poster (posted_by_user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS career_applications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            job_id INT NOT NULL,
            user_id INT NOT NULL,
            full_name VARCHAR(160) NOT NULL,
            email VARCHAR(190) NOT NULL,
            phone VARCHAR(40) DEFAULT NULL,
            date_of_birth DATE NULL DEFAULT NULL,
            age_at_apply TINYINT DEFAULT NULL,
            location VARCHAR(160) DEFAULT NULL,
            cover_note TEXT DEFAULT NULL,
            answers TEXT DEFAULT NULL,
            resume_url VARCHAR(400) DEFAULT NULL,
            portfolio_url VARCHAR(400) DEFAULT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'submitted',
            admin_note TEXT DEFAULT NULL,
            reviewed_by_user_id INT DEFAULT NULL,
            reviewed_at TIMESTAMP NULL DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_career_app (job_id, user_id),
            INDEX idx_career_app_job (job_id, status),
            INDEX idx_career_app_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        /* Self-heal: an earlier deploy created career_jobs without this column. */
        $c = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'career_jobs' AND COLUMN_NAME = 'was_approved'");
        if ((int) $c->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE career_jobs ADD COLUMN was_approved TINYINT(1) NOT NULL DEFAULT 0');
            // Anything already approved has, by definition, been approved once.
            $pdo->exec("UPDATE career_jobs SET was_approved = 1 WHERE status = 'approved'");
        }

        /* The date of birth lives on the user, not only on the application, so
           somebody who applies twice is not asked again — and cannot quietly
           give a different answer the second time. */
        $c = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'date_of_birth'");
        if ((int) $c->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE users ADD COLUMN date_of_birth DATE NULL DEFAULT NULL');
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('careers_ensure_schema: ' . $e->getMessage());
    }
    $ready = true;
}

/** Whole years old today, or null when the date is unusable. */
function careers_age_from_dob(?string $dob): ?int
{
    $dob = trim((string) $dob);
    if ($dob === '' || $dob === '0000-00-00') return null;
    try {
        $d = new DateTimeImmutable($dob);
    } catch (Throwable $e) {
        return null;
    }
    $now = new DateTimeImmutable('today');
    if ($d > $now) return null;
    $age = (int) $d->diff($now)->y;
    return ($age >= 0 && $age <= 120) ? $age : null;
}

/** The date of birth we already hold for this user, most trustworthy first.
 *  A registered student's record was checked by a teacher, so it wins over
 *  anything typed into a job form — a 16-year-old cannot type "18" past it. */
function careers_known_dob(int $userId): array
{
    careers_ensure_schema();
    try {
        $s = db()->prepare('SELECT date_of_birth FROM new_school_students WHERE user_id = ? AND date_of_birth IS NOT NULL LIMIT 1');
        $s->execute([$userId]);
        $dob = (string) ($s->fetchColumn() ?: '');
        if (careers_age_from_dob($dob) !== null) return ['dob' => $dob, 'source' => 'student_record'];
    } catch (Throwable $e) { /* the student tables may not exist yet */ }
    try {
        $s = db()->prepare('SELECT date_of_birth FROM users WHERE id = ? LIMIT 1');
        $s->execute([$userId]);
        $dob = (string) ($s->fetchColumn() ?: '');
        if (careers_age_from_dob($dob) !== null) return ['dob' => $dob, 'source' => 'profile'];
    } catch (Throwable $e) { /* fall through */ }
    return ['dob' => '', 'source' => ''];
}

/** What the apply form needs to know before it is drawn: can this person
 *  apply at all, and do we still have to ask for a date of birth? */
function careers_applicant_state(?array $user, int $jobId = 0): array
{
    careers_ensure_schema();
    if (!$user) return ['logged_in' => false, 'can_apply' => false, 'needs_dob' => true, 'age' => null, 'reason' => 'Sign in to apply.'];
    $known = careers_known_dob((int) $user['id']);
    $age = careers_age_from_dob($known['dob']);
    $applied = false;
    if ($jobId > 0) {
        $s = db()->prepare('SELECT status FROM career_applications WHERE job_id = ? AND user_id = ? LIMIT 1');
        $s->execute([$jobId, (int) $user['id']]);
        $applied = (string) ($s->fetchColumn() ?: '');
    }
    $state = [
        'logged_in' => true,
        'needs_dob' => $age === null,
        'dob_locked' => $known['source'] === 'student_record',
        'age' => $age,
        'applied_status' => $applied ?: null,
        'can_apply' => true,
        'reason' => '',
    ];
    // A role may ask for more than 18. Check the role's own floor, not just the
    // board's, or the page offers an Apply button that the server then refuses.
    $floor = CAREERS_MIN_AGE;
    if ($jobId > 0) {
        $j = db()->prepare('SELECT min_age FROM career_jobs WHERE id = ? LIMIT 1');
        $j->execute([$jobId]);
        $floor = max(CAREERS_MIN_AGE, (int) ($j->fetchColumn() ?: 0));
    }

    if ($applied) { $state['can_apply'] = false; $state['reason'] = 'You have already applied for this role.'; }
    elseif ($age !== null && $age < $floor) {
        $state['can_apply'] = false;
        $state['reason'] = $floor > CAREERS_MIN_AGE
            ? 'This role is open to applicants ' . $floor . ' and over.'
            : 'You must be ' . CAREERS_MIN_AGE . ' or older to apply. Students under ' . CAREERS_MIN_AGE
                . ' can look at internship opportunities inside the student dashboard instead.';
    }
    return $state;
}

function careers_decode_questions($raw): array
{
    if (is_array($raw)) $list = $raw;
    else {
        $d = json_decode((string) $raw, true);
        $list = is_array($d) ? $d : [];
    }
    $out = [];
    foreach ($list as $q) {
        $text = trim((string) (is_array($q) ? ($q['question'] ?? $q['text'] ?? '') : $q));
        if ($text === '') continue;
        $out[] = ['question' => mb_substr($text, 0, 240), 'required' => !is_array($q) || !empty($q['required'])];
        if (count($out) >= 8) break; // a job form, not an exam
    }
    return $out;
}

/** One row shaped for the public page — never leaks the reviewer or the
 *  decline reason, which are internal. */
function careers_public_row(array $r, bool $withBody = false): array
{
    $out = [
        'id' => (int) $r['id'],
        'org_name' => (string) $r['org_name'],
        'title' => (string) $r['title'],
        'employment_type' => (string) $r['employment_type'],
        'work_mode' => (string) $r['work_mode'],
        'location' => (string) ($r['location'] ?? ''),
        'compensation' => (string) ($r['compensation'] ?? ''),
        'summary' => (string) ($r['summary'] ?? ''),
        'skills' => (string) ($r['skills'] ?? ''),
        'min_age' => (int) $r['min_age'],
        'apply_deadline' => $r['apply_deadline'] ?: null,
        'status' => (string) $r['status'],
        'created_at' => (string) $r['created_at'],
        'closed' => careers_job_is_closed($r),
    ];
    if ($withBody) {
        $out['description'] = (string) ($r['description'] ?? '');
        $out['responsibilities'] = (string) ($r['responsibilities'] ?? '');
        $out['requirements'] = (string) ($r['requirements'] ?? '');
        $out['questions'] = careers_decode_questions($r['questions'] ?? '');
    }
    return $out;
}

/** Closed by hand, or the deadline has passed. Checked on read AND again on
 *  apply, so a page left open in a tab overnight cannot slip an application in. */
function careers_job_is_closed(array $job): bool
{
    if ((string) $job['status'] === 'closed') return true;
    $d = trim((string) ($job['apply_deadline'] ?? ''));
    return $d !== '' && $d !== '0000-00-00' && $d < date('Y-m-d');
}

/** The public board: approved jobs only, newest first, with search and filters. */
function careers_jobs_public(array $q): array
{
    careers_ensure_schema();
    $where = ["status = 'approved'"];
    $args = [];
    $search = trim((string) ($q['q'] ?? ''));
    if ($search !== '') {
        $where[] = '(title LIKE ? OR org_name LIKE ? OR skills LIKE ? OR location LIKE ?)';
        $like = '%' . $search . '%';
        array_push($args, $like, $like, $like, $like);
    }
    $type = (string) ($q['type'] ?? '');
    if (in_array($type, CAREER_EMPLOYMENT_TYPES, true)) { $where[] = 'employment_type = ?'; $args[] = $type; }
    $mode = (string) ($q['mode'] ?? '');
    if (in_array($mode, CAREER_WORK_MODES, true)) { $where[] = 'work_mode = ?'; $args[] = $mode; }
    // A closed or expired role stays reachable by its own link, but drops off
    // the list unless someone explicitly asks to see past roles.
    if (empty($q['include_closed'])) {
        $where[] = '(apply_deadline IS NULL OR apply_deadline >= CURDATE())';
    }
    $sql = 'FROM career_jobs WHERE ' . implode(' AND ', $where);

    $w = page_window($q, 12); $page = $w['page']; $per = $w['per']; $off = $w['offset'];
    $c = db()->prepare('SELECT COUNT(*) ' . $sql);
    $c->execute($args);
    $total = (int) $c->fetchColumn();

    $s = db()->prepare('SELECT * ' . $sql . ' ORDER BY created_at DESC, id DESC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off);
    $s->execute($args);
    $rows = array_map(static fn($r) => careers_public_row($r), $s->fetchAll());

    $t = db()->query("SELECT employment_type, COUNT(*) n FROM career_jobs
        WHERE status = 'approved' AND (apply_deadline IS NULL OR apply_deadline >= CURDATE())
        GROUP BY employment_type ORDER BY n DESC");
    return ['jobs' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'types' => $t->fetchAll()];
}

function careers_job_public(int $id): ?array
{
    careers_ensure_schema();
    $s = db()->prepare('SELECT * FROM career_jobs WHERE id = ? LIMIT 1');
    $s->execute([$id]);
    $row = $s->fetch();
    if (!$row || (string) $row['status'] !== 'approved') return null;
    /* Hold updated_at still while counting. The column is ON UPDATE
       CURRENT_TIMESTAMP and sitemap.php publishes it as <lastmod>, so without
       this every single page view would tell Google the posting had changed. */
    try {
        db()->prepare('UPDATE career_jobs SET views = views + 1, updated_at = updated_at WHERE id = ?')->execute([$id]);
    } catch (Throwable $e) { /* counting is not worth an error */ }
    return careers_public_row($row, true);
}

/** Create or edit a posting. Admin posts go live; everyone else's waits for
 *  review, and any edit by a non-admin sends it back to review. */
function careers_job_save(array $user, array $b, int $id = 0): array
{
    careers_ensure_schema();
    $role = (string) ($user['role'] ?? '');
    $isAdmin = in_array($role, ['admin', 'super_admin'], true);
    if (!in_array($role, CAREER_POSTER_ROLES, true)) json(['error' => 'You cannot post jobs.'], 403);

    $title = trim((string) field($b, 'title'));
    if ($title === '') json(['error' => 'Give the role a title.'], 422);
    $org = trim((string) field($b, 'org_name'));
    if ($org === '') $org = (string) ($user['full_name'] ?? '');
    if ($org === '') json(['error' => 'Say which organisation is hiring.'], 422);

    $type = (string) field($b, 'employment_type');
    if (!in_array($type, CAREER_EMPLOYMENT_TYPES, true)) $type = 'full_time';
    $mode = (string) field($b, 'work_mode');
    if (!in_array($mode, CAREER_WORK_MODES, true)) $mode = 'onsite';

    // 18 is the floor for this board and nobody can post below it — an
    // opportunity for a younger student belongs in the student dashboard,
    // where parent consent and the chat gates apply.
    $minAge = (int) ($b['min_age'] ?? CAREERS_MIN_AGE);
    $minAge = max(CAREERS_MIN_AGE, min(75, $minAge ?: CAREERS_MIN_AGE));

    $deadline = trim((string) field($b, 'apply_deadline'));
    if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) $deadline = '';

    $questions = careers_decode_questions($b['questions'] ?? []);

    $data = [
        'org_name' => mb_substr($org, 0, 160),
        'title' => mb_substr($title, 0, 180),
        'employment_type' => $type,
        'work_mode' => $mode,
        'location' => mb_substr(trim((string) field($b, 'location')), 0, 160),
        'compensation' => mb_substr(trim((string) field($b, 'compensation')), 0, 120),
        'summary' => mb_substr(trim((string) field($b, 'summary')), 0, 400),
        'description' => trim((string) field($b, 'description')),
        'responsibilities' => trim((string) field($b, 'responsibilities')),
        'requirements' => trim((string) field($b, 'requirements')),
        'skills' => mb_substr(trim((string) field($b, 'skills')), 0, 400),
        'min_age' => $minAge,
        'questions' => json_encode($questions, JSON_UNESCAPED_UNICODE),
        'apply_deadline' => $deadline !== '' ? $deadline : null,
    ];

    if ($id > 0) {
        $s = db()->prepare('SELECT * FROM career_jobs WHERE id = ? LIMIT 1');
        $s->execute([$id]);
        $job = $s->fetch();
        if (!$job) json(['error' => 'Job not found.'], 404);
        if (!$isAdmin && (int) $job['posted_by_user_id'] !== (int) $user['id']) json(['error' => 'That is not your posting.'], 403);
        // An admin editing keeps whatever status it had; a poster editing an
        // approved post sends it back for review, since the words changed.
        $status = $isAdmin ? (string) $job['status'] : 'pending';
        $set = [];
        $args = [];
        foreach ($data as $k => $v) { $set[] = "$k = ?"; $args[] = $v; }
        $set[] = 'status = ?'; $args[] = $status;
        $args[] = $id;
        db()->prepare('UPDATE career_jobs SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($args);
        return ['id' => $id, 'status' => $status,
            'message' => $status === 'pending' && !$isAdmin ? 'Saved — an admin will review the changes before it goes back up.' : 'Job updated.'];
    }

    $data['posted_by_user_id'] = (int) $user['id'];
    $data['poster_role'] = $role;
    $data['status'] = $isAdmin ? 'approved' : 'pending';
    if ($isAdmin) {
        $data['reviewed_by_user_id'] = (int) $user['id'];
        $data['reviewed_at'] = date('Y-m-d H:i:s');
        $data['was_approved'] = 1;
    }
    $cols = array_keys($data);
    db()->prepare('INSERT INTO career_jobs (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
        ->execute(array_values($data));
    $newId = (int) db()->lastInsertId();

    if (!$isAdmin) {
        careers_notify_admins('New job posting awaiting review',
            ($user['full_name'] ?? 'A partner') . " submitted a job posting.\n\nRole: {$data['title']}\nOrganisation: {$data['org_name']}\n\n"
            . "Review it under Admin -> Careers before it appears on the site.");
    }
    return ['id' => $newId, 'status' => $data['status'],
        'message' => $isAdmin ? 'Job posted.' : 'Submitted — an admin will review it before it appears on the site.'];
}

function careers_job_review(array $admin, int $id, string $decision, string $reason = ''): array
{
    careers_ensure_schema();
    if (!in_array($decision, CAREER_JOB_STATUSES, true)) json(['error' => 'Unknown decision.'], 422);
    $s = db()->prepare('SELECT * FROM career_jobs WHERE id = ? LIMIT 1');
    $s->execute([$id]);
    $job = $s->fetch();
    if (!$job) json(['error' => 'Job not found.'], 404);

    // was_approved never goes back down: it records that this posting passed
    // review once, which is what lets the poster reopen it without re-review.
    db()->prepare('UPDATE career_jobs SET status = ?, decline_reason = ?, reviewed_by_user_id = ?, reviewed_at = NOW(),
            was_approved = GREATEST(was_approved, ?) WHERE id = ?')
        ->execute([$decision, mb_substr($reason, 0, 400), (int) $admin['id'], $decision === 'approved' ? 1 : 0, $id]);

    // Tell whoever posted it what happened — silence after a submission is
    // the fastest way to lose a partner.
    if ((int) $job['posted_by_user_id'] > 0 && in_array($decision, ['approved', 'declined'], true)) {
        $u = db()->prepare('SELECT full_name, email FROM users WHERE id = ? LIMIT 1');
        $u->execute([(int) $job['posted_by_user_id']]);
        if ($poster = $u->fetch()) {
            $ok = $decision === 'approved';
            mail_queue_enqueue('career_job_review', (string) $poster['email'],
                $ok ? 'Your job posting is live' : 'About your job posting',
                'Hi ' . ($poster['full_name'] ?: 'there') . ",\n\n"
                . ($ok
                    ? "Your posting \"{$job['title']}\" is now on the careers page and open for applications."
                    : "Your posting \"{$job['title']}\" was not published." . ($reason !== '' ? "\n\nReason: $reason" : ''))
                . "\n\nYou can see it in your dashboard.\n");
        }
    }
    return ['message' => 'Job ' . $decision . '.'];
}

/** Everything an admin sees, with the application count alongside. */
function careers_jobs_admin(array $q): array
{
    careers_ensure_schema();
    $where = [];
    $args = [];
    $status = (string) ($q['status'] ?? '');
    if (in_array($status, CAREER_JOB_STATUSES, true)) { $where[] = 'j.status = ?'; $args[] = $status; }
    $search = trim((string) ($q['q'] ?? ''));
    if ($search !== '') { $where[] = '(j.title LIKE ? OR j.org_name LIKE ?)'; $args[] = "%$search%"; $args[] = "%$search%"; }
    $sql = 'FROM career_jobs j' . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

    $w = page_window($q, 20); $page = $w['page']; $per = $w['per']; $off = $w['offset'];
    $c = db()->prepare('SELECT COUNT(*) ' . $sql);
    $c->execute($args);
    $total = (int) $c->fetchColumn();

    $s = db()->prepare('SELECT j.*, u.full_name AS poster_name, u.email AS poster_email,
            (SELECT COUNT(*) FROM career_applications a WHERE a.job_id = j.id) AS applications,
            (SELECT COUNT(*) FROM career_applications a WHERE a.job_id = j.id AND a.status = \'submitted\') AS new_applications
        ' . str_replace('FROM career_jobs j', 'FROM career_jobs j LEFT JOIN users u ON u.id = j.posted_by_user_id', $sql)
        . ' ORDER BY (j.status = \'pending\') DESC, j.created_at DESC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off);
    $s->execute($args);
    $rows = $s->fetchAll();
    foreach ($rows as &$r) { $r['questions'] = careers_decode_questions($r['questions']); $r['closed'] = careers_job_is_closed($r); }
    unset($r);

    $counts = db()->query('SELECT status, COUNT(*) n FROM career_jobs GROUP BY status')->fetchAll();
    return ['jobs' => $rows, 'total' => $total, 'page' => $page, 'per' => $per, 'counts' => $counts];
}

/** The postings one sponsor/business owns. */
function careers_jobs_mine(int $userId): array
{
    careers_ensure_schema();
    $s = db()->prepare('SELECT j.*, (SELECT COUNT(*) FROM career_applications a WHERE a.job_id = j.id) AS applications
        FROM career_jobs j WHERE j.posted_by_user_id = ? ORDER BY j.created_at DESC');
    $s->execute([$userId]);
    $rows = $s->fetchAll();
    foreach ($rows as &$r) { $r['questions'] = careers_decode_questions($r['questions']); $r['closed'] = careers_job_is_closed($r); }
    unset($r);
    return $rows;
}

/** Apply. Login required, and 18 or over — both checked here, on the server,
 *  because that is the only place a check actually holds. */
function careers_apply(array $user, int $jobId, array $b): array
{
    careers_ensure_schema();
    $s = db()->prepare('SELECT * FROM career_jobs WHERE id = ? LIMIT 1');
    $s->execute([$jobId]);
    $job = $s->fetch();
    if (!$job || (string) $job['status'] !== 'approved') json(['error' => 'That role is no longer listed.'], 404);
    if (careers_job_is_closed($job)) json(['error' => 'Applications for this role have closed.'], 422);

    // Age. A student record beats anything typed in; otherwise we take the
    // date of birth given here and keep it on the account.
    $known = careers_known_dob((int) $user['id']);
    $dob = $known['dob'];
    if ($dob === '') {
        $dob = trim((string) field($b, 'date_of_birth'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) json(['error' => 'Enter your date of birth.'], 422);
    }
    $age = careers_age_from_dob($dob);
    if ($age === null) json(['error' => 'That date of birth does not look right.'], 422);
    $floor = max(CAREERS_MIN_AGE, (int) $job['min_age']);
    if ($age < $floor) {
        json(['error' => 'You must be ' . $floor . ' or older to apply for this role.'], 403);
    }
    if ($known['dob'] === '') {
        try { db()->prepare('UPDATE users SET date_of_birth = ? WHERE id = ?')->execute([$dob, (int) $user['id']]); } catch (Throwable $e) { /* not fatal */ }
    }

    // Required questions must actually be answered.
    $questions = careers_decode_questions($job['questions']);
    $given = $b['answers'] ?? [];
    if (!is_array($given)) $given = [];
    $answers = [];
    foreach ($questions as $i => $q) {
        $a = trim((string) ($given[$i] ?? ($given[(string) $i] ?? '')));
        if ($q['required'] && $a === '') json(['error' => 'Please answer: ' . $q['question']], 422);
        $answers[] = ['question' => $q['question'], 'answer' => mb_substr($a, 0, 2000)];
    }

    $name = trim((string) field($b, 'full_name')) ?: (string) ($user['full_name'] ?? '');
    $email = trim((string) field($b, 'email')) ?: (string) ($user['email'] ?? '');
    if ($name === '') json(['error' => 'Your name is required.'], 422);
    // Checked rather than trusted: a typo here is an applicant who never hears
    // back, and a stored address nobody can reach is worse than no address.
    $email = require_email($email);

    $row = [
        'job_id' => $jobId,
        'user_id' => (int) $user['id'],
        'full_name' => mb_substr($name, 0, 160),
        'email' => mb_substr($email, 0, 190),
        'phone' => mb_substr(trim((string) field($b, 'phone')), 0, 40),
        'date_of_birth' => $dob,
        'age_at_apply' => $age,
        'location' => mb_substr(trim((string) field($b, 'location')), 0, 160),
        'cover_note' => mb_substr(trim((string) field($b, 'cover_note')), 0, 5000),
        'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE),
        'resume_url' => mb_substr(trim((string) field($b, 'resume_url')), 0, 400),
        'portfolio_url' => mb_substr(trim((string) field($b, 'portfolio_url')), 0, 400),
    ];
    try {
        $cols = array_keys($row);
        db()->prepare('INSERT INTO career_applications (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($row));
    } catch (PDOException $e) {
        if ((string) $e->getCode() === '23000') json(['error' => 'You have already applied for this role.'], 409);
        throw $e;
    }
    $appId = (int) db()->lastInsertId();

    /* The confirmation goes to the address on the ACCOUNT, not to whatever was
       typed into the form. A contact address someone else owns is fine to store
       and to reply to by hand, but sending to it on submit would turn the form
       into a way of mailing strangers from our domain. */
    $confirmTo = (string) ($user['email'] ?? '') ?: $email;
    mail_queue_enqueue('career_application_received', $confirmTo, 'We received your application',
        "Hi $name,\n\nThank you for applying for {$job['title']} at {$job['org_name']}.\n\n"
        . "Your application is with the team now. We will email you when its status changes.\n\n"
        . "- The Frantz Coutard team\n");
    careers_notify_admins('New application: ' . $job['title'],
        "$name applied for {$job['title']} ({$job['org_name']}).\n\nEmail: $email\nAge: $age\n\n"
        . "Open Admin -> Careers -> Applications to read it.");

    return ['id' => $appId, 'message' => 'Application sent. Check your email for the confirmation.'];
}

/** Applications, for an admin or for the sponsor/business that owns the job. */
function careers_applications(array $q, ?int $ownerUserId = null): array
{
    careers_ensure_schema();
    $where = [];
    $args = [];
    if ($ownerUserId !== null) { $where[] = 'j.posted_by_user_id = ?'; $args[] = $ownerUserId; }
    $jobId = (int) ($q['job_id'] ?? 0);
    if ($jobId > 0) { $where[] = 'a.job_id = ?'; $args[] = $jobId; }
    $status = (string) ($q['status'] ?? '');
    if (in_array($status, CAREER_APP_STATUSES, true)) { $where[] = 'a.status = ?'; $args[] = $status; }
    $search = trim((string) ($q['q'] ?? ''));
    if ($search !== '') { $where[] = '(a.full_name LIKE ? OR a.email LIKE ?)'; $args[] = "%$search%"; $args[] = "%$search%"; }
    $sql = 'FROM career_applications a JOIN career_jobs j ON j.id = a.job_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

    $w = page_window($q, 20); $page = $w['page']; $per = $w['per']; $off = $w['offset'];
    $c = db()->prepare('SELECT COUNT(*) ' . $sql);
    $c->execute($args);
    $total = (int) $c->fetchColumn();

    $s = db()->prepare('SELECT a.*, j.title AS job_title, j.org_name ' . $sql
        . ' ORDER BY (a.status = \'submitted\') DESC, a.created_at DESC LIMIT ' . (int) $per . ' OFFSET ' . (int) $off);
    $s->execute($args);
    $rows = $s->fetchAll();
    foreach ($rows as &$r) {
        $d = json_decode((string) $r['answers'], true);
        $r['answers'] = is_array($d) ? $d : [];
        /* A hiring partner needs to know the person is old enough, not their
           birthday. Age is enough to make the decision; the date itself is
           extra personal data with no purpose outside our own audit. */
        if ($ownerUserId !== null) unset($r['date_of_birth'], $r['reviewed_by_user_id']);
    }
    unset($r);
    return ['applications' => $rows, 'total' => $total, 'page' => $page, 'per' => $per];
}

function careers_application_update(array $actor, int $id, string $status, string $note = ''): array
{
    careers_ensure_schema();
    if (!in_array($status, CAREER_APP_STATUSES, true)) json(['error' => 'Unknown status.'], 422);
    $s = db()->prepare('SELECT a.*, j.title AS job_title, j.org_name, j.posted_by_user_id, u.email AS account_email
        FROM career_applications a
        JOIN career_jobs j ON j.id = a.job_id
        LEFT JOIN users u ON u.id = a.user_id
        WHERE a.id = ? LIMIT 1');
    $s->execute([$id]);
    $app = $s->fetch();
    if (!$app) json(['error' => 'Application not found.'], 404);
    $isAdmin = in_array((string) ($actor['role'] ?? ''), ['admin', 'super_admin'], true);
    if (!$isAdmin && (int) $app['posted_by_user_id'] !== (int) $actor['id']) json(['error' => 'That is not your posting.'], 403);

    db()->prepare('UPDATE career_applications SET status = ?, admin_note = ?, reviewed_by_user_id = ?, reviewed_at = NOW() WHERE id = ?')
        ->execute([$status, mb_substr($note, 0, 2000), (int) $actor['id'], $id]);

    $said = [
        'shortlisted' => 'has been shortlisted',
        'accepted' => 'has been accepted',
        'declined' => 'was not taken forward this time',
    ];
    if (isset($said[$status])) {
        $body = 'Hi ' . $app['full_name'] . ",\n\n"
            . "Your application for {$app['job_title']} at {$app['org_name']} {$said[$status]}."
            . ($note !== '' ? "\n\nNote from the team:\n$note" : '')
            . "\n\n- The Frantz Coutard team\n";
        /* Both addresses when they differ. The account address is the one we
           know belongs to the applicant, so the news always reaches them; the
           address they wrote on the form is where they asked to be contacted.
           Sending only to the form address would mean a mistyped — or someone
           else's — address quietly swallows the answer. */
        $to = array_values(array_unique(array_filter([
            strtolower(trim((string) ($app['account_email'] ?? ''))),
            strtolower(trim((string) $app['email'])),
        ])));
        foreach ($to as $addr) {
            mail_queue_enqueue('career_application_status', $addr, 'Update on your application', $body);
        }
    }
    return ['message' => 'Application marked ' . $status . '.'];
}

/** What one person has applied for — shown on their own dashboard. */
function careers_my_applications(int $userId): array
{
    careers_ensure_schema();
    $s = db()->prepare('SELECT a.id, a.status, a.created_at, a.reviewed_at, a.admin_note,
            j.id AS job_id, j.title AS job_title, j.org_name, j.employment_type, j.location
        FROM career_applications a JOIN career_jobs j ON j.id = a.job_id
        WHERE a.user_id = ? ORDER BY a.created_at DESC');
    $s->execute([$userId]);
    return $s->fetchAll();
}

/** One mail to every admin — the team is small, so no digest needed. */
function careers_notify_admins(string $subject, string $body): void
{
    try {
        $rows = db()->query("SELECT email, full_name FROM users WHERE role IN ('admin','super_admin') AND email <> ''")->fetchAll();
        foreach ($rows as $a) {
            mail_queue_enqueue('career_admin_alert', (string) $a['email'], $subject, $body);
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('careers_notify_admins: ' . $e->getMessage());
    }
}

/* ---------------- Blog: draft and scheduling ---------------- */

/** Add the publishing state to a posts table that predates it. Everything
 *  already in there was live, so it stays live — a migration must never take
 *  a published article off the site. */
function posts_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    try {
        $pdo = db();
        $c = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'status'");
        if ((int) $c->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE posts ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT 'published' AFTER is_featured");
            $pdo->exec("UPDATE posts SET status = 'published'");
            $pdo->exec('ALTER TABLE posts ADD INDEX idx_posts_live (status, published_at)');
        }
        /* updated_at: when an editor last saved the article. Feeds the
           dateModified of its BlogPosting markup. Deliberately NULL for existing
           rows (and not ON UPDATE CURRENT_TIMESTAMP): stamping every old article
           with the migration date would claim they were just edited. */
        $u = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'posts' AND COLUMN_NAME = 'updated_at'");
        if ((int) $u->fetchColumn() === 0) {
            $pdo->exec('ALTER TABLE posts ADD COLUMN updated_at DATETIME NULL DEFAULT NULL');
        }
    } catch (Throwable $e) {
        if (app_debug()) error_log('posts_ensure_schema: ' . $e->getMessage());
    }
    $ready = true;
}

const POST_STATUSES = ['draft', 'published'];

/** The timezone the site's editorial day runs on. The program is a New York
 *  one, so "today" means today in New York — not wherever the database server
 *  happens to sit, and not wherever the editor happens to be sitting. */
function site_timezone(): string
{
    $tz = trim((string) env('APP_TIMEZONE', 'America/New_York'));
    return $tz !== '' && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'America/New_York';
}

/** Today's date on the site's clock, as Y-m-d. */
function site_today(): string
{
    try {
        return (new DateTimeImmutable('now', new DateTimeZone(site_timezone())))->format('Y-m-d');
    } catch (Throwable $e) {
        return date('Y-m-d');
    }
}

/* What the public may see. Two conditions, one meaning: the author marked it
   published AND its date has arrived. Keeping the date as the go-live moment
   means there is no separate "scheduled" state to fall out of step — a post
   dated next Tuesday simply appears next Tuesday.
   NULL dates are treated as live: they predate scheduling and were visible.

   The date comes from PHP, not from MySQL's CURDATE(). CURDATE() answers in
   whatever timezone the database session is set to, which on a US host is
   hours behind an editor in India — so an article published "today" sat
   invisible while the admin, reading the browser's clock, insisted it was
   live. One clock now decides, and it is the site's.
   The value is produced by date(), never by a request, so embedding it is safe. */
function posts_live_sql(): string
{
    return "status = 'published' AND (published_at IS NULL OR published_at <= '" . site_today() . "')";
}

/** Draft, Scheduled or Published — what to show the admin, worked out rather
 *  than stored, so it cannot disagree with the row. */
function post_state(array $post): string
{
    if ((string) ($post['status'] ?? 'published') !== 'published') return 'draft';
    $d = trim((string) ($post['published_at'] ?? ''));
    return ($d !== '' && $d !== '0000-00-00' && $d > site_today()) ? 'scheduled' : 'published';
}

/** Where readers came from, over the last N days.
 *
 *  post_reads has recorded the referrer since day one and nothing has ever
 *  shown it, so "how do people find the blog" had a stored answer nobody
 *  could see. Grouped by host, because the full URL is noise: forty Facebook
 *  permalinks are one answer, "Facebook", not forty.
 *
 *  An empty referrer is genuinely useful and is kept as Direct — someone who
 *  typed the address, opened a bookmark, or followed a link from a mail app
 *  or a messenger, which strips it. Our own host is folded into "This site".
 */
function post_referrers(int $days = 30, int $limit = 8): array
{
    post_engagement_ensure_schema();
    $days = max(1, min(365, $days));
    $s = db()->prepare("SELECT referrer FROM post_reads WHERE created_at >= (NOW() - INTERVAL ? DAY)");
    $s->execute([$days]);

    $own = strtolower((string) parse_url((string) env('APP_URL', ''), PHP_URL_HOST));
    $counts = [];
    foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $ref) {
        $ref = trim((string) $ref);
        if ($ref === '') { $label = 'Direct'; }
        else {
            $host = strtolower((string) parse_url($ref, PHP_URL_HOST));
            if ($host === '') { $label = 'Direct'; }
            else {
                $host = preg_replace('/^www\./', '', $host);
                $label = ($own !== '' && $host === preg_replace('/^www\./', '', $own)) ? 'This site' : $host;
            }
        }
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }
    arsort($counts);
    $total = array_sum($counts);
    $out = [];
    foreach (array_slice($counts, 0, $limit, true) as $label => $n) {
        $out[] = ['source' => $label, 'opens' => $n, 'share' => $total > 0 ? round($n * 100 / $total) : 0];
    }
    return ['sources' => $out, 'total' => $total];
}


/* ---------------------------------------------------------------------------
 * Awards: optional clickable source ("Official Nassau County announcement - ...").
 * Self-healing: guarded ALTERs, then the 2026-12-04 handoff citation is added once.
 * ------------------------------------------------------------------------- */
function awards_ensure_schema(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    try {
        // Table not created yet (fresh install before db/awards.sql) - nothing to heal.
        $t = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'awards'")->fetchColumn();
        if ($t === 0) return;
        $has = static function (string $col) use ($pdo): bool {
            $q = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'awards' AND COLUMN_NAME = ?");
            $q->execute([$col]);
            return (int) $q->fetchColumn() > 0;
        };
        if (!$has('source_url'))   $pdo->exec('ALTER TABLE awards ADD COLUMN source_url VARCHAR(500) DEFAULT NULL');
        if (!$has('source_label')) $pdo->exec('ALTER TABLE awards ADD COLUMN source_label VARCHAR(200) DEFAULT NULL');

        // Developer handoff 2026-12-04, Fix B. Insert-once: matched on title + year so an
        // admin edit (e.g. adding the source link) is never overwritten on a later deploy.
        $title = 'Nassau County Legislature Citation — Gift of Writing Foundation';
        $q = $pdo->prepare('SELECT COUNT(*) FROM awards WHERE title = ? AND year = ?');
        $q->execute([$title, '2024']);
        if ((int) $q->fetchColumn() === 0) {
            $pdo->prepare(
                'INSERT INTO awards (title, year, level, presenter, short_text, description, image, is_featured, sort_order, source_label)
                 VALUES (?, ?, ?, ?, ?, ?, NULL, 0, 5, ?)'
            )->execute([
                $title, '2024', 'County',
                'Legislators Carrié Solages and Siela A. Bynoe',
                'Received at the Gift of Writing Foundation’s 11th Annual Fundraising Gala at Westbury Manor, March 15, 2024.',
                'On March 15, 2024, Frantz Coutard received a Nassau County Legislature Citation during the Gift of Writing Foundation’s 11th Annual Fundraising Gala at Westbury Manor. The recognition was presented by Legislators Carrié Solages and Siela A. Bynoe. Coutard previously served as President of the Gift of Writing Foundation.',
                'Official Nassau County announcement — March 19, 2024',
            ]);
        }
        $ready = true;
    } catch (Throwable $e) {
        if (app_debug()) error_log('awards_ensure_schema: ' . $e->getMessage());
    }
}

/* Developer handoff 2026-12-04, Fix A: the Radio Télé Solidarité panel in the Media Center.
 * Insert-once on title, so the admin can add the source link / image afterwards. */
function media_handoff_20261204_seed(): void
{
    static $ready = false;
    if ($ready) return;
    $pdo = db();
    try {
        $t = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'media_items'")->fetchColumn();
        if ($t === 0) return;
        $title = 'Haitian Entrepreneurship and Business Leadership Panel — Radio Télé Solidarité';
        $q = $pdo->prepare('SELECT COUNT(*) FROM media_items WHERE title = ?');
        $q->execute([$title]);
        if ((int) $q->fetchColumn() === 0) {
            $copy = 'In November 2020, Frantz Coutard participated in a Radio Télé Solidarité panel discussion on Haitian entrepreneurship, business development and the Haitian business community in New York.';
            $pdo->prepare(
                "INSERT INTO media_items (title, type, summary, body, image, link_url, published_at, is_featured, sort_order)
                 VALUES (?, 'interview', ?, ?, NULL, NULL, '2020-11-22', 0, 20)"
            )->execute([$title, $copy, $copy]);
        }
        $ready = true;
    } catch (Throwable $e) {
        if (app_debug()) error_log('media_handoff_20261204_seed: ' . $e->getMessage());
    }
}

/* A source link must be a real http(s) URL - anything else (javascript:, data:, bare text) is dropped. */
function award_source_url(string $url): ?string
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 500) return null;
    return preg_match('#^https?://[^\s<>"\']+$#i', $url) === 1 ? $url : null;
}

/* Image library + Official Photography Gallery (descriptive file names, optimization, alt text,
   /photos, image sitemap). Its own file so this one does not grow further; always loaded with lib. */
require_once __DIR__ . '/images.php';
