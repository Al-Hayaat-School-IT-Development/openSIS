<?php
/**
 * StudentIngest.php — write-side companion to the read-only api/ endpoints.
 *
 * Accepts a JSON student payload from the al-hayaat website (POST) and creates
 * the student + enrollment + guardians in openSIS, replicating the "Add a
 * Student" insert sequence (students -> user_file_upload -> login_authentication
 * -> medical_info -> student_enrollment -> people/students_join_people/
 * student_address). Authenticated with api_key/api_secret against api_info, the
 * same credential table the read endpoints use.
 *
 * Idempotent: a student already matching first+last+birthdate is returned as-is
 * (created:false) rather than duplicated, so a retried push is safe.
 *
 * Response (JSON): { "student_id": <int>, "created": <bool> }
 * On error:        { "error": "<message>" } with a 4xx/5xx status.
 */

header('Content-Type: application/json');
error_reporting(E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_WARNING);

function fail($status, $message) {
    http_response_code($status);
    echo json_encode(array('error' => $message));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'Method not allowed. Use POST.');
}

// Data.php is regenerated from environment at container start (see
// docker-entrypoint.sh) and defines $DatabaseServer/Username/Password/Name/Port.
require_once(__DIR__ . '/../Data.php');

$conn = @new mysqli($DatabaseServer, $DatabaseUsername, $DatabasePassword, $DatabaseName, (int)$DatabasePort);
if ($conn->connect_errno) {
    fail(500, 'Database connection failed.');
}
$conn->set_charset('utf8');

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) {
    fail(400, 'Invalid JSON body.');
}

// ── Auth ────────────────────────────────────────────────────────────────────
$api_key = isset($body['api_key']) ? (string)$body['api_key'] : '';
$api_secret = isset($body['api_secret']) ? (string)$body['api_secret'] : '';
$auth = $conn->prepare('SELECT id FROM api_info WHERE api_key = ? AND api_secret = ? LIMIT 1');
$auth->bind_param('ss', $api_key, $api_secret);
$auth->execute();
$auth->store_result();
if ($auth->num_rows === 0) {
    fail(401, 'Invalid credentials.');
}
$auth->close();

// ── Small helpers ────────────────────────────────────────────────────────────
function e($conn, $v) { return $conn->real_escape_string((string)$v); }

/** First column of the first row, or null. */
function scalar($conn, $sql) {
    $res = $conn->query($sql);
    if ($res && ($row = $res->fetch_row())) return $row[0];
    return null;
}

function column_exists($conn, $table, $col) {
    $t = e($conn, $table); $c = e($conn, $col);
    return scalar($conn, "SHOW COLUMNS FROM `$t` LIKE '$c'") !== null;
}

/** INSERT an assoc array of column=>value (NULLs pass through). Returns insert id. */
function insert_row($conn, $table, $data) {
    $cols = array(); $vals = array();
    foreach ($data as $c => $v) {
        $cols[] = "`$c`";
        $vals[] = ($v === null) ? 'NULL' : "'" . e($conn, $v) . "'";
    }
    $sql = "INSERT INTO `$table` (" . implode(',', $cols) . ") VALUES (" . implode(',', $vals) . ")";
    if (!$conn->query($sql)) {
        throw new Exception("insert into $table failed: " . $conn->error);
    }
    return $conn->insert_id;
}

/**
 * Resolve a lookup label (ethnicity/language) to its id, auto-creating the row
 * if absent. Runs BEFORE the main transaction so the lookup persists even if a
 * later step rolls back. Returns null for a blank label or on any error — these
 * fields are optional and must never block an enrollment.
 */
function resolve_lookup($conn, $table, $id_col, $name_col, $label) {
    $label = trim((string)$label);
    if ($label === '') return null;
    try {
        $esc = e($conn, $label);
        $existing = scalar($conn, "SELECT `$id_col` FROM `$table` WHERE LOWER(`$name_col`) = LOWER('$esc') LIMIT 1");
        if ($existing !== null) return (int)$existing;
        if ($conn->query("INSERT INTO `$table` (`$name_col`) VALUES ('$esc')")) {
            return (int)$conn->insert_id;
        }
    } catch (Exception $ex) { /* fall through */ }
    return null;
}

function s($body, $section, $key, $default = '') {
    if (isset($body[$section]) && is_array($body[$section]) && isset($body[$section][$key])) {
        return trim((string)$body[$section][$key]);
    }
    return $default;
}

// ── Resolve school year + school (single school) ─────────────────────────────
$sy = $conn->query(
    'SELECT syear, school_id, start_date FROM school_years
     WHERE start_date <= CURDATE() AND end_date >= CURDATE()
     ORDER BY syear DESC LIMIT 1'
);
$sy = $sy ? $sy->fetch_assoc() : null;
if (!$sy) {
    fail(500, 'No active school year configured in openSIS for today.');
}
$syear = (int)$sy['syear'];
$school_id = (int)$sy['school_id'];
$syear_start = $sy['start_date'];

// ── Student core fields ──────────────────────────────────────────────────────
$firstName = s($body, 'student', 'firstName');
$lastName = s($body, 'student', 'lastName');
if ($firstName === '' || $lastName === '') {
    fail(422, 'Student first and last name are required.');
}
$middleName = s($body, 'student', 'middleName');
$gender = s($body, 'student', 'gender');
if ($gender !== 'Male' && $gender !== 'Female') $gender = 'N/A';
$birthdate = s($body, 'student', 'dateOfBirth');
$altId = preg_replace('/[^0-9]/', '', s($body, 'student', 'altId')); // OEN, digits only

// ── Idempotency: already in openSIS? ─────────────────────────────────────────
$existing_id = scalar(
    $conn,
    "SELECT student_id FROM students
     WHERE LOWER(first_name) = LOWER('" . e($conn, $firstName) . "')
       AND LOWER(last_name)  = LOWER('" . e($conn, $lastName) . "')
       AND birthdate = '" . e($conn, $birthdate) . "' LIMIT 1"
);
if ($existing_id !== null) {
    echo json_encode(array('student_id' => (int)$existing_id, 'created' => false));
    exit;
}

// ── Resolve enrollment references (grade is mandatory) ───────────────────────
$gradeTitle = s($body, 'enrollment', 'gradeTitle');
$grade_id = scalar(
    $conn,
    "SELECT id FROM school_gradelevels
     WHERE school_id = $school_id AND LOWER(title) = LOWER('" . e($conn, $gradeTitle) . "') LIMIT 1"
);
if ($grade_id === null) {
    fail(422, "Grade '" . $gradeTitle . "' is not configured in openSIS School Setup.");
}

$sectionName = s($body, 'enrollment', 'sectionName');
if ($sectionName !== '') {
    $section_id = scalar(
        $conn,
        "SELECT id FROM school_gradelevel_sections
         WHERE school_id = $school_id AND LOWER(name) = LOWER('" . e($conn, $sectionName) . "') LIMIT 1"
    );
} else {
    $section_id = scalar(
        $conn,
        "SELECT id FROM school_gradelevel_sections WHERE school_id = $school_id ORDER BY sort_order, id LIMIT 1"
    );
}

// Prefer an "enrollment" (add) code — openSIS codes end their type in 'E'.
$enrollment_code = scalar(
    $conn,
    "SELECT id FROM student_enrollment_codes WHERE syear = $syear AND type LIKE '%E' ORDER BY id LIMIT 1"
);
if ($enrollment_code === null) {
    $enrollment_code = scalar($conn, "SELECT id FROM student_enrollment_codes WHERE syear = $syear ORDER BY id LIMIT 1");
}

$calendar_id = scalar(
    $conn,
    "SELECT calendar_id FROM school_calendars WHERE syear = $syear AND school_id = $school_id ORDER BY calendar_id LIMIT 1"
);

$startDate = s($body, 'enrollment', 'startDate');
if ($startDate === '') $startDate = $syear_start;

// Optional lookups (never fatal) — resolve BEFORE the transaction.
$ethnicity_label = s($body, 'student', 'ethnicity');
$language_label = s($body, 'student', 'language');
$ethnicity_id = resolve_lookup($conn, 'ethnicity', 'ethnicity_id', 'ethnicity_name', $ethnicity_label);
$language_id = resolve_lookup($conn, 'language', 'language_id', 'language_name', $language_label);

// Handle the renamed-column variant: a fresh CE 9.3 install renames
// students.ethnicity/language to integer FKs ethnicity_id/language_id, but guard
// for either so the insert can't fail on a column name.
$eth_col = column_exists($conn, 'students', 'ethnicity_id') ? 'ethnicity_id' : 'ethnicity';
$lang_col = column_exists($conn, 'students', 'language_id') ? 'language_id' : 'language';

// ── Write everything in one transaction ──────────────────────────────────────
$conn->begin_transaction();
try {
    // (a) students
    $studentRow = array(
        'first_name' => $firstName,
        'middle_name' => ($middleName === '' ? null : $middleName),
        'last_name' => $lastName,
        'gender' => $gender,
        'birthdate' => ($birthdate === '' ? null : $birthdate),
        'alt_id' => ($altId === '' ? null : $altId),
    );
    // Store id or name depending on the live column type.
    $studentRow[$eth_col] = ($eth_col === 'ethnicity_id')
        ? $ethnicity_id
        : ($ethnicity_label === '' ? null : $ethnicity_label);
    $studentRow[$lang_col] = ($lang_col === 'language_id')
        ? $language_id
        : ($language_label === '' ? null : $language_label);

    $student_id = insert_row($conn, 'students', $studentRow);

    // (b) student photo -> user_file_upload (FILE_INFO='stuimg'), if provided.
    if (isset($body['photo']) && is_array($body['photo']) && !empty($body['photo']['base64'])) {
        $content = base64_decode($body['photo']['base64'], true);
        if ($content !== false && strlen($content) > 0 && strlen($content) <= 8 * 1024 * 1024) {
            $pname = isset($body['photo']['fileName']) ? (string)$body['photo']['fileName'] : 'photo.jpg';
            $ptype = isset($body['photo']['contentType']) ? (string)$body['photo']['contentType'] : 'image/jpeg';
            $psize = (string)strlen($content);
            $profile3 = 3;
            $stmt = $conn->prepare(
                "INSERT INTO user_file_upload (user_id, profile_id, school_id, syear, name, size, type, content, file_info)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'stuimg')"
            );
            $nullBlob = null;
            $stmt->bind_param('iiiisssb', $student_id, $profile3, $school_id, $syear, $pname, $psize, $ptype, $nullBlob);
            $stmt->send_long_data(7, $content);
            if (!$stmt->execute()) { throw new Exception('photo insert failed: ' . $stmt->error); }
            $stmt->close();
        }
    }

    // (c) login_authentication (student profile). Username/password left null —
    // matches openSIS's own add flow; a real login can be provisioned later.
    insert_row($conn, 'login_authentication', array(
        'user_id' => $student_id,
        'profile_id' => 3,
    ));

    // (d) medical_info stub (openSIS always creates one).
    insert_row($conn, 'medical_info', array(
        'student_id' => $student_id,
        'syear' => $syear,
        'school_id' => $school_id,
    ));

    // (e) medical alerts — one row per non-empty item. Health number is not a
    // native openSIS field, so it is stored here as a note.
    $today = date('Y-m-d');
    $healthNumber = s($body, 'medical', 'healthNumber');
    $healthVersion = s($body, 'medical', 'healthVersion');
    $healthExpiry = s($body, 'medical', 'healthExpiry');
    $alerts = array();
    if ($healthNumber !== '') {
        $note = 'Health number: ' . $healthNumber
            . ($healthVersion !== '' ? ' (version ' . $healthVersion . ')' : '')
            . ($healthExpiry !== '' ? ', expires ' . $healthExpiry : '');
        $alerts[] = $note;
    }
    foreach (array(
        'conditions' => 'Medical conditions',
        'behavioralConditions' => 'Behavioral/cognitive',
        'allergies' => 'Allergies/diet',
        'medication' => 'Continuous medication',
        'other' => 'Other',
    ) as $key => $label) {
        $val = s($body, 'medical', $key);
        if ($val !== '') $alerts[] = $label . ': ' . $val;
    }
    foreach ($alerts as $title) {
        insert_row($conn, 'student_medical_alerts', array(
            'student_id' => $student_id,
            'title' => $title,
            'alert_date' => $today,
        ));
    }

    // (f) student_enrollment
    insert_row($conn, 'student_enrollment', array(
        'student_id' => $student_id,
        'syear' => $syear,
        'school_id' => $school_id,
        'grade_id' => $grade_id,
        'section_id' => $section_id,       // may be null
        'enrollment_code' => $enrollment_code, // may be null
        'calendar_id' => $calendar_id,     // may be null
        'start_date' => $startDate,
        'next_school' => $school_id,
    ));

    // (g) guardians -> people + students_join_people (+ Home Address for primary)
    $guardians = (isset($body['guardians']) && is_array($body['guardians'])) ? $body['guardians'] : array();
    foreach ($guardians as $g) {
        if (!is_array($g)) continue;
        $gFirst = isset($g['firstName']) ? trim((string)$g['firstName']) : '';
        $gLast = isset($g['lastName']) ? trim((string)$g['lastName']) : '';
        if ($gFirst === '' && $gLast === '') continue;
        $isPrimary = !empty($g['isPrimary']);
        $person_id = insert_row($conn, 'people', array(
            'current_school_id' => $school_id,
            'profile' => 'parent',
            'profile_id' => 4,
            'first_name' => $gFirst,
            'last_name' => $gLast,
            'cell_phone' => isset($g['cellPhone']) ? (string)$g['cellPhone'] : null,
            'home_phone' => isset($g['homePhone']) ? (string)$g['homePhone'] : null,
            'email' => (isset($g['email']) && $g['email'] !== '') ? (string)$g['email'] : null,
            'custody' => !empty($g['custody']) ? 'Y' : null,
        ));
        insert_row($conn, 'students_join_people', array(
            'student_id' => $student_id,
            'person_id' => $person_id,
            'relationship' => isset($g['relationship']) && $g['relationship'] !== '' ? (string)$g['relationship'] : 'Guardian',
            'emergency_type' => $isPrimary ? 'Primary' : 'Other',
        ));
        if ($isPrimary && isset($g['address']) && is_array($g['address'])) {
            $a = $g['address'];
            insert_row($conn, 'student_address', array(
                'student_id' => $student_id,
                'syear' => $syear,
                'school_id' => $school_id,
                'street_address_1' => isset($a['street']) ? (string)$a['street'] : null,
                'street_address_2' => (isset($a['unit']) && $a['unit'] !== '') ? (string)$a['unit'] : null,
                'city' => isset($a['city']) ? (string)$a['city'] : null,
                'state' => isset($a['province']) ? (string)$a['province'] : null,
                'zipcode' => isset($a['postalCode']) ? (string)$a['postalCode'] : null,
                'type' => 'Home Address',
            ));
        }
    }

    // (h) emergency contact -> people + students_join_people (flagged emergency)
    $eFirst = s($body, 'emergency', 'firstName');
    $eLast = s($body, 'emergency', 'lastName');
    if ($eFirst !== '' || $eLast !== '') {
        $ep_id = insert_row($conn, 'people', array(
            'current_school_id' => $school_id,
            'profile' => 'parent',
            'profile_id' => 4,
            'first_name' => $eFirst,
            'last_name' => $eLast,
            'cell_phone' => s($body, 'emergency', 'phone', null),
        ));
        insert_row($conn, 'students_join_people', array(
            'student_id' => $student_id,
            'person_id' => $ep_id,
            'relationship' => s($body, 'emergency', 'relationship', 'Emergency'),
            'is_emergency' => 'Y',
            'emergency_type' => 'Secondary',
        ));
    }

    $conn->commit();
    echo json_encode(array('student_id' => (int)$student_id, 'created' => true));
} catch (Exception $ex) {
    $conn->rollback();
    fail(500, 'Ingest failed: ' . $ex->getMessage());
}
