<?php
/**
 * StudentIngest.php — write-side companion to the read-only api/ endpoints.
 *
 * Accepts a JSON student payload from the al-hayaat website (POST) and creates
 * the student + enrollment + contacts in openSIS, replicating the "Add a
 * Student" insert sequence (students -> user_file_upload -> login_authentication
 * -> medical_info -> student_enrollment -> people/students_join_people/
 * student_address). Authenticated with api_key/api_secret against api_info, the
 * same credential table the read endpoints use.
 *
 * Two openSIS conventions this file has to honour, both learned the hard way
 * (see modules/students/includes/AddressInc.php and GeneralInfoInc.php):
 *
 *   1. A contact is only VISIBLE if it has a student_address row pointing back
 *      at it. openSIS reads every contact with
 *        FROM people p, student_address sa
 *        WHERE p.STAFF_ID = sa.PEOPLE_ID AND sa.PEOPLE_ID IS NOT NULL
 *      so a people row with no matching address row renders as a card with
 *      every field blank — only the relationship (read separately from
 *      students_join_people) shows. Every contact therefore gets an address
 *      row whose `type` is its slot, even when we have no address to put in it.
 *
 *   2. The three contact slots are students_join_people.emergency_type
 *      'Primary' / 'Secondary' / 'Other'. Primary and Secondary are the two
 *      named cards on the Addresses & Contacts tab; 'Other' is the contact
 *      list beneath them. Guardians fill the slots in order; the family's
 *      outside emergency contact goes to 'Other' with is_emergency = 'Y',
 *      which is the "This is an emergency contact" checkbox.
 *
 * Idempotent: a student already matching first+last+birthdate is returned as-is
 * (created:false) rather than duplicated, so a retried push is safe. It does
 * NOT update an existing student — a changed household needs an edit in
 * openSIS (or a delete + re-push).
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
// Match the grade on EITHER title or short_name: School Setup holds both
// ('Junior Kindergarten' / 'JK'), and the website's grade list is a mix of the
// two ('JK', 'SK', 'Grade 1'). Matching title alone rejected every JK and SK
// applicant. Whitespace is collapsed so 'Grade  1' still resolves.
$gradeTitle = s($body, 'enrollment', 'gradeTitle');
$gradeNeedle = e($conn, preg_replace('/\s+/', ' ', trim($gradeTitle)));
$grade_id = scalar(
    $conn,
    "SELECT id FROM school_gradelevels
     WHERE school_id = $school_id
       AND (LOWER(TRIM(title)) = LOWER('$gradeNeedle') OR LOWER(TRIM(short_name)) = LOWER('$gradeNeedle'))
     ORDER BY sort_order, id LIMIT 1"
);
if ($grade_id === null) {
    // Name what IS configured — this error is the one an office admin sees, and
    // guessing which spelling openSIS wants is the whole problem.
    $configured = array();
    if ($res = $conn->query("SELECT title, short_name FROM school_gradelevels WHERE school_id = $school_id ORDER BY sort_order, id")) {
        while ($row = $res->fetch_assoc()) {
            $configured[] = $row['title'] . ' (' . $row['short_name'] . ')';
        }
    }
    fail(422, "Grade '" . $gradeTitle . "' is not configured in openSIS School Setup."
        . (count($configured) ? ' Configured grades: ' . implode(', ', $configured) . '.' : ''));
}

// Section is optional in openSIS. Resolve only what was asked for — the old
// "fall back to the first section by sort order" put every student, whatever
// their grade, into whichever section happened to sort first.
$sectionName = s($body, 'enrollment', 'sectionName');
$section_id = null;
if ($sectionName !== '') {
    $section_id = scalar(
        $conn,
        "SELECT id FROM school_gradelevel_sections
         WHERE school_id = $school_id AND LOWER(TRIM(name)) = LOWER('" . e($conn, trim($sectionName)) . "') LIMIT 1"
    );
}

// The code for a brand-new enrolment is the one whose type is 'Add' ("New" in
// the stock seed). Matching type LIKE '%E' hit 'TrnE' first and stamped every
// new student "Transferred In".
$enrollment_code = scalar(
    $conn,
    "SELECT id FROM student_enrollment_codes WHERE syear = $syear AND type = 'Add' ORDER BY id LIMIT 1"
);
if ($enrollment_code === null) {
    // No add code configured: an enrol-transfer code is the next best thing.
    $enrollment_code = scalar(
        $conn,
        "SELECT id FROM student_enrollment_codes WHERE syear = $syear AND type = 'TrnE' ORDER BY id LIMIT 1"
    );
}

// Honour the school's default calendar when one is marked, else the first.
$calendar_id = scalar(
    $conn,
    "SELECT calendar_id FROM school_calendars
     WHERE syear = $syear AND school_id = $school_id
     ORDER BY (default_calendar = 'Y') DESC, calendar_id LIMIT 1"
);

// Start date follows openSIS's own Add-a-Student rule (Student.php): the school
// year's start if the year has not begun yet, otherwise today. Using the year
// start unconditionally backdated a September enrolment to 1 July.
$startDate = s($body, 'enrollment', 'startDate');
if ($startDate === '') {
    $startDate = ($syear_start > date('Y-m-d')) ? $syear_start : date('Y-m-d');
}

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

// Custom student fields. openSIS stores a custom field's value in
// students.CUSTOM_<custom_fields.id>, so the column name depends on the id the
// row happened to get — resolve by title (see migrations/001) rather than
// hardcoding CUSTOM_1. A field the school has not created is simply skipped.
$custom_values = array();
foreach (array(
    'Previous School' => s($body, 'student', 'previousSchool'),
    'How They Heard About Us' => s($body, 'additional', 'howDidYouHear'),
    'Additional Notes' => s($body, 'additional', 'additionalNotes'),
) as $title => $value) {
    if ($value === '') continue;
    $cf_id = scalar($conn, "SELECT id FROM custom_fields WHERE title = '" . e($conn, $title) . "' LIMIT 1");
    if ($cf_id === null) continue;
    $col = 'CUSTOM_' . (int)$cf_id;
    if (!column_exists($conn, 'students', $col)) continue;
    $custom_values[$col] = $value;
}

// openSIS renders a contact only if people.profile_id is one of the 'parent'
// profiles (AddressInc.php builds its profile dropdown from user_profiles).
// It is 4 in the stock seed, but read it rather than assume.
$parent_profile_id = scalar($conn, "SELECT id FROM user_profiles WHERE profile = 'parent' ORDER BY id LIMIT 1");
if ($parent_profile_id === null) $parent_profile_id = 4;

$guardians_in = (isset($body['guardians']) && is_array($body['guardians']))
    ? array_values($body['guardians'])
    : array();

/** '' -> NULL, so openSIS stores an absent field as absent. */
function blank_to_null($v) {
    $v = trim((string)$v);
    return $v === '' ? null : $v;
}

/**
 * A student_address row. `$type` is the slot ('Home Address', 'Primary',
 * 'Secondary', 'Other'); `$people_id` is NULL only for the student's own home
 * address. `$a` is the website's address shape and may be null, in which case
 * the row exists purely to make its contact visible.
 */
function address_row($student_id, $syear, $school_id, $type, $people_id, $a) {
    $a = is_array($a) ? $a : array();
    return array(
        'student_id' => $student_id,
        'syear' => $syear,
        'school_id' => $school_id,
        'street_address_1' => blank_to_null(isset($a['street']) ? $a['street'] : ''),
        'street_address_2' => blank_to_null(isset($a['unit']) ? $a['unit'] : ''),
        'city' => blank_to_null(isset($a['city']) ? $a['city'] : ''),
        'state' => blank_to_null(isset($a['province']) ? $a['province'] : ''),
        'zipcode' => blank_to_null(isset($a['postalCode']) ? $a['postalCode'] : ''),
        'type' => $type,
        'people_id' => $people_id,
    );
}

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
    foreach ($custom_values as $col => $value) {
        $studentRow[$col] = $value;
    }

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

    // (g) the student's own home address (type 'Home Address', people_id NULL).
    // Taken from the primary guardian, who carries the household address.
    $household_address = (isset($guardians_in[0]['address']) && is_array($guardians_in[0]['address']))
        ? $guardians_in[0]['address']
        : null;
    if ($household_address !== null) {
        insert_row($conn, 'student_address', address_row(
            $student_id, $syear, $school_id, 'Home Address', null, $household_address
        ));
    }

    // (h) contacts. Guardians take the Primary and Secondary slots in the order
    // the website sent them, any further guardians land in the 'Other' list,
    // and the family's outside emergency contact goes to 'Other' flagged as an
    // emergency contact. Every one of them also gets a student_address row
    // carrying its people_id — see convention (1) at the top of this file.
    $contacts = array();
    foreach ($guardians_in as $g) {
        if (!is_array($g)) continue;
        $gFirst = isset($g['firstName']) ? trim((string)$g['firstName']) : '';
        $gLast = isset($g['lastName']) ? trim((string)$g['lastName']) : '';
        if ($gFirst === '' && $gLast === '') continue;
        $contacts[] = array(
            'firstName' => $gFirst,
            'lastName' => $gLast,
            'relationship' => (isset($g['relationship']) && $g['relationship'] !== '') ? (string)$g['relationship'] : 'Guardian',
            'cellPhone' => isset($g['cellPhone']) ? $g['cellPhone'] : '',
            'homePhone' => isset($g['homePhone']) ? $g['homePhone'] : '',
            'email' => isset($g['email']) ? $g['email'] : '',
            'custody' => !empty($g['custody']),
            'isEmergency' => false,
            // Guardians share the household address.
            'address' => $household_address,
        );
    }

    $eFirst = s($body, 'emergency', 'firstName');
    $eLast = s($body, 'emergency', 'lastName');
    if ($eFirst !== '' || $eLast !== '') {
        $contacts[] = array(
            'firstName' => $eFirst,
            'lastName' => $eLast,
            'relationship' => s($body, 'emergency', 'relationship', 'Emergency'),
            'cellPhone' => s($body, 'emergency', 'phone'),
            'homePhone' => '',
            'email' => '',
            'custody' => false,
            // Forced into 'Other' below: the emergency contact is not a
            // guardian, so it must not displace a parent from a named slot.
            'isEmergency' => true,
            'address' => null,
        );
    }

    $guardian_slots = array('Primary', 'Secondary');
    $guardian_index = 0;
    foreach ($contacts as $c) {
        if ($c['isEmergency'] || $guardian_index >= count($guardian_slots)) {
            $slot = 'Other';
        } else {
            $slot = $guardian_slots[$guardian_index];
            $guardian_index++;
        }

        $person_id = insert_row($conn, 'people', array(
            'current_school_id' => $school_id,
            'profile' => 'parent',
            'profile_id' => $parent_profile_id,
            'first_name' => $c['firstName'],
            'last_name' => $c['lastName'],
            'cell_phone' => blank_to_null($c['cellPhone']),
            'home_phone' => blank_to_null($c['homePhone']),
            'email' => blank_to_null($c['email']),
            'custody' => $c['custody'] ? 'Y' : null,
        ));
        insert_row($conn, 'students_join_people', array(
            'student_id' => $student_id,
            'person_id' => $person_id,
            'relationship' => $c['relationship'],
            'is_emergency' => $c['isEmergency'] ? 'Y' : null,
            'emergency_type' => $slot,
        ));
        // The row that makes the contact visible. It is written even when we
        // have no address for them — openSIS's contact query joins on
        // people_id, so without this row the whole card renders empty.
        insert_row($conn, 'student_address', address_row(
            $student_id, $syear, $school_id, $slot, $person_id, $c['address']
        ));
    }

    $conn->commit();
    echo json_encode(array('student_id' => (int)$student_id, 'created' => true));
} catch (Exception $ex) {
    $conn->rollback();
    fail(500, 'Ingest failed: ' . $ex->getMessage());
}
