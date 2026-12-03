<?php
// Run with php tests/shutdown-tracking.php /path/to/uslims_stack/tests.
// Use a test database user with CREATE TEMPORARY TABLES permission.
if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(1);
}
require_once $argv[1] . '/support/gridctl/extract-functions.php';
gridctl_extract_functions(dirname(__DIR__) . '/submitone.php');

function write_logl($message, $level = 0) {
    global $cancelBeforeWrite, $db_handle;
    if ($cancelBeforeWrite && strpos($message, 'marking FAILED') !== false) {
        $db_handle->query("UPDATE autoflowAnalysis SET status='CANCELED', rowVersion=rowVersion+1");
    }
}

function mail_submission_fail_to_admin($reason, $accepted = false) {
    $GLOBALS['notices'][] = [$reason, $accepted];
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$lims_db = getenv('TEST_LIMS_DB');
if (!$lims_db) {
    throw new RuntimeException('Set TEST_LIMS_DB to the test database.');
}
$db_handle = new mysqli(getenv('TEST_DB_HOST'), getenv('TEST_DB_USER'), getenv('TEST_DB_PASS'),
                        $lims_db, (int) (getenv('TEST_DB_PORT') ?: 3306));
$db_handle->query("CREATE TEMPORARY TABLE autoflowAnalysis (
    requestID INT PRIMARY KEY, status VARCHAR(20), statusMsg TEXT, rowVersion INT)");
$ID = 1;
$id_field = 'requestID';
$self = 'submitone.php';
$warning = 'job 481 was accepted but not fully recorded; do not resubmit: result insert failed';

foreach ([
    // stage, dedicated warning, fallback reason, concurrent cancel, final stage, expected mail flags
    ['READY',     $warning, '',       false, 'FAILED',    [true]],
    ['READY',     '',       $warning, false, 'FAILED',    [true]],
    ['SUBMITTED', $warning, '',       false, 'SUBMITTED', [true]],
    ['READY',     '',       'queue refused the job', false, 'FAILED', [false]],
    ['READY',     $warning, '',       true,  'CANCELED',  []],
] as [$stage, $gridctl_submission_tracking_warning, $gridctl_submission_failure_reason,
      $cancelBeforeWrite, $expectedStage, $expectedFlags]) {
    $notices = [];
    $seed = $db_handle->prepare("REPLACE INTO autoflowAnalysis VALUES (1, ?, '', 1)");
    $seed->bind_param('s', $stage);
    $seed->execute();
    submitone_shutdown_handler();
    [$status, $reason] = $db_handle->query('SELECT status, statusMsg FROM autoflowAnalysis')->fetch_row();
    if ($status !== $expectedStage || array_column($notices, 1) !== $expectedFlags
        || ($expectedFlags === [true] && $notices[0][0] !== $warning)
        || ($status === 'FAILED' && $expectedFlags === [true] && $reason !== $warning)) {
        throw new RuntimeException("Unexpected stage or tracking notice for $stage: " . json_encode([$status, $reason, $notices]));
    }
}
echo "Shutdown tracking checks passed.\n";
