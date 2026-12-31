<?php

# begin to build up data in replacement of queue_setup_1,2,3.php in prep for 2DSA_? submit

$self = __FILE__;

$notes = <<<__EOD
usage: $self db ID

1. finds db.autoflowAnalysis with requestID = ID
2. finds associated db.analysisprofile
3. loads any related tables needed to build up \$_SESSION
4. converts XML -> JSON to setup the job

__EOD;

if ( count( $argv ) != 3 ) {
    echo $notes;
    exit;
}

$us3bin = exec( "ls -d ~us3/lims/bin" );
require_once __DIR__ . '/gridctl_bootstrap.php';
require_once __DIR__ . '/dispatch_policy.php';
## Pulled into its own function, not a bare top-level statement, so a test
## driven through gridctl_extract_functions() (tokenizer-based, pulls only
## function bodies -- see tests/support/gridctl/extract-functions.php) can
## call this directly to simulate "ran before anything else touches
## $admin_email", the same as this script's own top-level call to it does.
##
## $admin_email itself gets overwritten later, once the job's own instance
## config.php loads ($php_base below), with that instance's contact
## address, not the site admin's. mail_submission_fail_to_admin() below
## reads this dedicated copy instead of the raw global, so every failure
## mail goes to the site admin regardless of when in the run it fires, not
## only the ones that happen to run before the instance config loads.
## The host's org name is captured with it, since the instance config also overwrites $org_name.
function capture_site_admin_email() {
    global $admin_email, $site_admin_email, $org_name, $site_org_name;
    $site_admin_email = $admin_email ?? null;
    $site_org_name    = $org_name ?? null;
}
capture_site_admin_email();

## The pages this script drives leave the admin notice for this submission to
## mail_submission_fail_to_admin() below (common's submit_slurm checks this).
define( 'US3_GRIDCTL_SUBMISSION', true );

# ********* start user defines *************

$poll_sleep_seconds = 30;

$logging_level = 3;

$dumpfilebase = "/home/us3/lims/etc/submit";
if ( !is_dir( $dumpfilebase ) ) {
    mkdir( $dumpfilebase );
}

# www_uslims3 — use value from listen-config.php if set, otherwise production default
$www_uslims3 = isset( $www_uslims3 ) ? $www_uslims3 : "/srv/www/htdocs/uslims3";

# ********* end user defines ***************

# ********* start admin defines *************
$db                                = "gfac";
$submit_request_table_name         = "autoflowAnalysis";
$submit_request_history_table_name = "autoflowAnalysisHistory";
$id_field                          = "requestID";
$processing_key                    = "submitted";
# ********* end admin defines ***************

$cli_errors = [];

function quote_fix( $str ) {
    return str_replace( "'", "*", $str );
}

function check_cli_errors() {
    global $cli_errors;
    if ( count( $cli_errors ) ) {
        echo implode( "\n", $cli_errors ) . "\n";
        fail_job();
        exit(-1);
    }
}

## The Reason field has no guard against
## whatever an included page's $cli_errors/error_get_last() text happens
## to contain -- an included web page's own fatal can leave HTML tags or
## a print_r()/var_export() dump of a response structure in there, which
## then goes out verbatim as a several-hundred-character unreadable blob.
## Pure (no mail/global access) so it is testable on strings alone, same
## pattern as every other decision function in this file.
## Three more things an included page
## can leave in here besides HTML tags -- a print_r()-style array
## index marker ("[0] => ", left behind when something upstream dumped an
## array instead of joining it), the identical error duplicated, and a
## byte-count truncation that can split a multi-byte UTF-8 character in
## two, leaving invalid UTF-8 in the mail body.
function format_mail_reason( $reason, $max_length = 500 ) {
    ## Lines, <br> and ';' all separate items; an item repeated, or contained in a longer one, is given once.
    $text  = preg_replace( '/\[\d+\]\s*=>\s*/', '', strip_tags( preg_replace( '#<br\s*/?>#i', "\n", (string) $reason ) ) );
    $items = array_unique( array_filter( array_map( function ( $item ) { return trim( (string) preg_replace( '/\s+/', ' ', $item ) ); },
                                                    preg_split( '/[;\r\n]+/', $text ) ), 'strlen' ) );
    $items = array_filter( $items, function ( $item ) use ( $items ) {
        foreach ( $items as $other ) {
            if ( $other !== $item && strpos( $other, $item ) !== false ) {
                return false;
            }
        }
        return true;
    } );
    $text  = implode( '; ', $items );
    if ( strlen( $text ) > $max_length ) {
        ## Byte cut backed off past UTF-8 continuation bytes (10xxxxxx) to a character start, so
        ## no character is split; plain PHP, since a host may lack php-mbstring.
        $cut = $max_length;
        while ( $cut > 0 && ( ord( $text[ $cut ] ) & 0xC0 ) === 0x80 ) {
            $cut--;
        }
        $text = substr( $text, 0, $cut ) . '... (truncated)';
    }
    return $text;
}

## Neither fail_job() nor error() ever told anyone a submission failed --
## both only ever wrote statusMsg to the DB. $org_name/$admin_email/
## $servhost all come from listen-config.php, same as mail_to_admin()
## (jobmonitor/job_functions.php) already reads for a running job's own failure
## mail -- that function isn't reused directly here since its message
## format is written for a job already mid-poll ($updateTime/$status/
## $cluster), not a submission that never got that far.
## A breaker trip, an sbatch rejection or
## an "outcome unknown" result sent 2-3 of these for the one failure --
## fail_job()/error() mail explicitly and then either exit() or fall
## through to the script's natural end, both of which still run
## submitone_shutdown_handler() (a registered shutdown function always
## runs), and that handler mails again itself whenever it finds the row's
## status still isn't FAILED/dealt with by the time it re-checks (a status
## UPDATE that raced, failed, or simply hadn't committed yet). Each call
## site reasoned about its own single path, not about every OTHER path
## that can also reach a mail for the exact same request. A per-request
## sent-once guard here, not another status check at each call site, is
## what actually guarantees "exactly one," regardless of which path (or
## combination of paths) gets there.
$submission_fail_mail_sent = [];
function mail_submission_fail_to_admin( $reason, $accepted = false ) {
    global $org_name, $site_org_name;
    global $site_admin_email;
    global $servhost;
    global $lims_db;
    global $ID;
    global $submission_fail_mail_sent;

    if ( !empty( $submission_fail_mail_sent[ $ID ] ) ) {
        return $submission_fail_mail_sent[ $ID ] === true;
    }

    $to = $site_admin_email ?? '';
    if ( $to === '' ) {
        $to = 'root@localhost';
        ## Into submit.log with this run's other output, not the listener's udp.log.
        echo "listen-config.php sets no admin_email; sending the submission failure notice for $ID to $to\n";
    }
    $from_name = $site_org_name ?? $org_name ?? 'LIMS';

    $headers  = "From: $from_name Admin<$to>"  . "\n";
    $headers .= "Reply-To: $from_name<$to>"    . "\n";
    $headers .= "X-Mailer: PHP v" . phpversion()        . "\n";
    $headers .= "MIME-Version: 1.0"                     . "\n";
    $headers .= "Content-Transfer-Encoding: 8bit"       . "\n";

    $subject = $accepted ? "US3 Submission Tracking Warning" : "US3 Submission Failure Notification";
    $summary = $accepted ? "UltraScan job was accepted on $servhost but tracking is incomplete. Do not resubmit."
                         : "UltraScan job submission failed on $servhost:";
    $message = "$summary\n\n"
             . "Database       :  $lims_db\n"
             . "Request ID     :  $ID\n"
             . "Reason         :  " . format_mail_reason( $reason ) . "\n";

    $sent = mail( $to, $subject, $message, $headers );
    if ( !$sent ) {
        echo "the submission failure notice to $to was not accepted for delivery\n";
    }
    ## Set once the mail is handed off, so a fatal while building it does not silence the next path;
    ## 'failed' keeps it at one attempt while still answering that it did not go out.
    $submission_fail_mail_sent[ $ID ] = $sent ? true : 'failed';
    return $sent;
}

function fail_job() {
    global $lims_db;
    global $cli_errors;
    global $submit_request_table_name;
    global $id_field;
    global $ID;
    global $db_handle;
    global $self;

    $use_cli_errors = preg_replace( '/ERROR: \S*\.php /', 'ERROR: ', $cli_errors );
    ## Bound, so the reason keeps its apostrophes in statusMsg and the mail.
    $joined_errors  = implode( '; ', $use_cli_errors );

    $query     = "UPDATE {$lims_db}.{$submit_request_table_name} SET status='FAILED', statusMsg=? WHERE {$id_field} = " . (int) $ID;
    $statement = mysqli_prepare( $db_handle, $query );
    $result    = $statement && mysqli_stmt_bind_param( $statement, 's', $joined_errors ) && mysqli_stmt_execute( $statement );
    if ( $statement ) {
        mysqli_stmt_close( $statement );
    }

    if ( !$result ) {
        write_logl( "$self: error updating table {$submit_request_table_name} {$id_field} {$ID} status FAILED. query $query", 0 );
    }

    mail_submission_fail_to_admin( $joined_errors );
}

function write_logl( $msg, $this_level = 0 ) {
    global $logging_level;
    global $self;
    if ( $logging_level >= $this_level ) {
        write_log( "{$self}: " . $msg );
    }
}

function error( $msg, $fail_job = true ) {
    write_logl( $msg );

    global $lims_db;
    global $submit_request_table_name;
    global $id_field;
    global $ID;
    global $db_handle;
    global $self;

    if ( $fail_job ) {
        ## Bound, so the reason keeps its apostrophes, as fail_job() does.
        $query     = "UPDATE {$lims_db}.{$submit_request_table_name} SET status='FAILED', statusMsg=? WHERE {$id_field} = " . (int) $ID;
        $statusMsg = "Error submitting job: $msg";
        $statement = mysqli_prepare( $db_handle, $query );
        $result    = $statement && mysqli_stmt_bind_param( $statement, 's', $statusMsg ) && mysqli_stmt_execute( $statement );
        if ( $statement ) {
            mysqli_stmt_close( $statement );
        }

        if ( !$result ) {
            write_logl( "$self: error updating table {$submit_request_table_name} {$id_field} {$ID} status FAILED. query $query", 0 );
        }

        mail_submission_fail_to_admin( "Error submitting job: $msg" );
    }
    exit(-1);
}

if ( !function_exists( 'debug_json' ) ) {
    function debug_json( $msg, $json ) {
        return;
    }
}

function db_obj_result( $db_handle, $query ) {
    $result = mysqli_query( $db_handle, $query );

    if ( !$result || !$result->num_rows ) {
        write_logl( "db query failed : $query" );
        exit;
    }

    if ( $result->num_rows > 1 ) {
        write_logl( "WARNING: db query returned " . $result->num_rows . " rows : $query" );
    }

    return mysqli_fetch_object( $result );
}

## The channel_parms attributes of a triple's own cell, channel and optics. A triple that no row names gets
## the rows' settings only when they are all the same, otherwise null.
function channel_settings( $rows, $triple ) {
    $parts        = explode( '.', $triple );
    $channel      = $parts[ 0 ] . ( $parts[ 1 ] ?? '' );
    $interference = ( $parts[ 2 ] ?? '' ) === 'Interference';
    $settings     = [];
    foreach ( $rows as $row ) {
        if ( !isset( $row->{'@attributes'} ) ) {
            continue;
        }
        $named = explode( ':', $row->{'@attributes'}->{'channel'} ?? '', 3 );
        if ( strcasecmp( trim( $named[ 0 ] ), $channel ) === 0 &&
             ( stripos( trim( $named[ 1 ] ?? '' ), 'interf' ) === 0 ) === $interference ) {
            return $row->{'@attributes'};
        }
        $values = (array) $row->{'@attributes'};
        unset( $values[ 'channel' ] );
        $settings[ json_encode( $values ) ] = $row->{'@attributes'};
    }
    return count( $settings ) === 1 ? reset( $settings ) : null;
}

function truestr( $val ) {
    return $val ? "true" : "false";
}

$lims_db = $argv[ 1 ];
$ID      = $argv[ 2 ];

## The included web pages read their instance from LIMS_INSTANCE (via
## uslims3/config.php, which exits without it). submitctl.php serves every
## instance from one process and cannot set it, so publish $lims_db here.
if ( getenv( 'LIMS_INSTANCE' ) !== $lims_db ) {
    putenv( "LIMS_INSTANCE=$lims_db" );
}
$_SERVER[ 'LIMS_INSTANCE' ] = $lims_db;

if ( !is_dir( $dumpfilebase ) ) {
    write_logl( "ERROR $dumpfilebase is not a directory, logs will not be stored!\n" );
}

$dumpfile = "{$dumpfilebase}/$lims_db-$ID.txt";
global $dumpfile;
if ( file_exists( $dumpfile ) ) {
    unlink( $dumpfile );
}

write_logl( "Starting" );
// Process-start receipt on stderr (submitctl's submit.log), even when logging
// goes to a file, so a child that never started is distinguishable.
fwrite( STDERR, "$self: starting submission for $lims_db request $ID\n" );

do {
    $db_handle = mysqli_connect( $dbhost, $user, $passwd, $db );
    if ( !$db_handle ) {
        write_logl( "could not connect to mysql: $dbhost, $user, $db. Will retry in {$poll_sleep_seconds}s" );
        sleep( $poll_sleep_seconds );
    }
} while ( !$db_handle );

write_logl( "connected to mysql: $dbhost, $user, $db.", 2 );

## The included web pages can fatal or exit() without reaching our error
## handlers, and submitctl.php never times out a READY row. If we shut down
## with the row still READY, fail the local stage. Slurm may already have accepted the job.
##
## A named function, not an inline closure:
## gridctl_extract_functions() (the test-support tokenizer this file's own
## tests already depend on) deliberately skips an anonymous closure -- it
## has no name to extract a standalone function under -- so the inline
## version could never be driven directly in a test at all.
function submitone_shutdown_handler() {
    global $db_handle, $lims_db, $submit_request_table_name, $id_field, $ID, $self;

    if ( ! $db_handle ) {
        return;
    }

    if ( ! mysqli_select_db( $db_handle, $lims_db ) ) {
        return;
    }

    $request_id = (int) $ID;
    $statement  = mysqli_prepare( $db_handle,
        "SELECT status, statusMsg, rowVersion FROM autoflowAnalysis WHERE requestID = ?" );
    if ( ! $statement ) {
        return;
    }
    mysqli_stmt_bind_param( $statement, 'i', $request_id );
    if ( ! mysqli_stmt_execute( $statement ) ) {
        mysqli_stmt_close( $statement );
        return;
    }

    $result = mysqli_stmt_get_result( $statement );
    if ( ! $result || ! ( $row = mysqli_fetch_object( $result ) ) ) {
        mysqli_stmt_close( $statement );
        return;
    }
    mysqli_stmt_close( $statement );
    ## SUBMIT_TIMEOUT (from markAutoflowSubmitFailed) also has no Slurm job, and
    ## submitctl reads it as still in progress, so it is failed here the same way.
    $status = strtoupper( $row->{'status'} );
    global $gridctl_submission_failure_reason;
    $tracking_warning = $GLOBALS['gridctl_submission_tracking_warning'] ?? '';
    if ( $tracking_warning === '' && preg_match( '/^job .* was accepted but not fully recorded; do not resubmit:/',
                                                 $gridctl_submission_failure_reason ?? '' ) ) {
        $tracking_warning = $gridctl_submission_failure_reason;
    }
    if ( $status === 'SUBMITTED' ) {
        if ( $tracking_warning !== '' ) {
            write_logl( "$self: {$id_field} {$ID}: $tracking_warning", 0 );
            mail_submission_fail_to_admin( $tracking_warning, true );
        }
        return;
    }
    if ( $status !== 'READY' && $status !== 'SUBMIT_TIMEOUT' ) {
        return;
    }
    ## A pool stage received for dispatch stays READY until the worker reports.
    if ( ! empty( $GLOBALS[ 'dispatch_intake_committed' ] ) ) {
        return;
    }

    ## A page this script include()s (e.g.
    ## require_authorized_cluster(), lib/utility.php) can exit() with its
    ## own specific, already-known reason for refusing -- $gridctl_
    ## submission_failure_reason, when set, is that exact reason, checked
    ## before falling back to PHP's own error_get_last(), which only ever
    ## reports an unrelated incidental warning/notice (confirmed: "Undefined
    ## index: authenticatePAM" from links.php on a PAM+GMP site), never the
    ## actual refusal.
    if ( $tracking_warning !== '' ) {
        $msg = $tracking_warning;
    } elseif ( isset( $gridctl_submission_failure_reason ) && $gridctl_submission_failure_reason !== '' ) {
        $msg = "submitone.php aborted: $gridctl_submission_failure_reason";
    } else {
        $last = error_get_last();
        $msg  = $last === null
                ? "submitone.php exited without submitting the job"
                : "submitone.php aborted: " . $last[ 'message' ];
        ## common's own reason says whether the job may have been submitted.
        if ( $status === 'SUBMIT_TIMEOUT' && trim( (string) $row->{'statusMsg'} ) !== '' ) {
            $msg = $row->{'statusMsg'};
        }
    }

    if ( ! empty( $GLOBALS[ 'cluster_config_errors' ] ) ) {
        write_logl( "$self: cluster configuration: "
                    . implode( '; ', array_unique( $GLOBALS[ 'cluster_config_errors' ] ) ), 0 );
    }

    write_logl( "$self: {$id_field} {$ID} still $status at shutdown, marking FAILED: $msg", 0 );

    ## Only the row as read: a cancel or a recorded submission since then is kept.
    $row_version = (int) $row->{'rowVersion'};
    $statement = mysqli_prepare( $db_handle,
        "UPDATE autoflowAnalysis SET status = 'FAILED', statusMsg = ? WHERE requestID = ? AND rowVersion = ?" );
    if ( ! $statement ) {
        return;
    }
    mysqli_stmt_bind_param( $statement, 'sii', $msg, $request_id, $row_version );
    $executed = mysqli_stmt_execute( $statement );
    $changed  = $executed && mysqli_stmt_affected_rows( $statement ) !== 1;
    mysqli_stmt_close( $statement );
    if ( $changed ) {
        write_logl( "$self: {$id_field} {$ID} changed since it was read at shutdown; left as it is", 0 );
        return;
    }

    ## A refused cluster, a page fatal,
    ## or any other exit through this shutdown handler used to only ever
    ## write $msg to statusMsg -- nothing here ever mailed anyone, unlike
    ## fail_job()/error() below, which already call mail_submission_fail_
    ## to_admin(). This is the one remaining choke point every such exit
    ## passes through, so it is the one place that has to mail, not one
    ## more path that bypasses it.
    mail_submission_fail_to_admin( $msg, $tracking_warning !== '' );
}

register_shutdown_function( 'submitone_shutdown_handler' );

$autoflowanalysis = db_obj_result( $db_handle,
    "SELECT clusterDefault, tripleName, filename, invID, aprofileGUID, statusJson FROM {$lims_db}.{$submit_request_table_name} WHERE {$id_field}=$ID" );

$cluster    = $autoflowanalysis->{'clusterDefault'};
$statusJson = json_decode( $autoflowanalysis->{"statusJson"} );
debug_json( "after fetch, decode", $statusJson );

if ( !isset( $statusJson->{ $processing_key } ) ||
     empty( $statusJson->{ $processing_key } ) ) {
    write_logl( "AutoflowAnalysis db {$lims_db} {$id_field} $ID is NOT {$processing_key}", 1 );
    exit;
}

$stage  = $statusJson->{ $processing_key };
$triple = str_replace( ".Interference", ".660", $autoflowanalysis->{ 'tripleName' } );
$invID  = $autoflowanalysis->{ 'invID' };

write_logl( "job $ID found. stage to submit " . json_encode( $stage, JSON_PRETTY_PRINT ) );

$aprofileguid = $autoflowanalysis->{ 'aprofileGUID' };

$analysisprofile = db_obj_result( $db_handle,
    "SELECT * FROM {$lims_db}.analysisprofile WHERE aprofileGUID='{$aprofileguid}'" );

write_logl( "aprofileGUID $aprofileguid found", 3 );

$xmljson = json_decode( json_encode( simplexml_load_string( $analysisprofile->{ 'xml' } ) ) );

debug_json( "analysisprofile's xml in json:", $xmljson );

$xmljsonfilename = $xmljson->{ 'analysis_profile' }->{ '@attributes' }->{ 'name' };
$xmljsonguid     = $xmljson->{ 'analysis_profile' }->{ '@attributes' }->{ 'guid' };
$aprofilename    = $analysisprofile->{'name'};
$aaname          = $autoflowanalysis->{'filename'};

if ( $xmljsonfilename != $aprofilename ||
     $xmljsonfilename != $aaname ) {
    write_logl( "table name inconsistencies $xmljsonfilename vs $aprofilename vs $aaname" );
}

write_logl( "analysisprofile filename $aaname triplename $triple" );

$rawdata = db_obj_result( $db_handle,
    "select rawDataID, filename from {$lims_db}.rawData where filename like '{$aaname}.%.{$triple}%'" );

echo json_encode( $rawdata, JSON_PRETTY_PRINT ) . "\n";

$editdata = db_obj_result( $db_handle,
    "select editedDataID, filename from {$lims_db}.editedData where filename like '{$aaname}.%.{$triple}%'" );

echo json_encode( $editdata, JSON_PRETTY_PRINT ) . "\n";

$person = db_obj_result( $db_handle,
    "select personID, personGUID, fname, lname, phone, email, userlevel, advancelevel, clusterAuthorizations " .
    "from {$lims_db}.people where personID='{$invID}'" );

echo json_encode( $person, JSON_PRETTY_PRINT ) . "\n";

$clusterAuth = explode( ":", $person->{'clusterAuthorizations'} );

echo "personid:" . $person->{'personID'} . "\n";

$php_base = "{$www_uslims3}/{$lims_db}";
chdir( $php_base );

set_include_path( get_include_path() . PATH_SEPARATOR . $php_base );

$person->{'userlevel'} = 2;
## From listen-config.php; the job records a submitter address, so an unset one falls back as the notices do.
$autoflow_admin_email        = trim( (string) $admin_email ) !== '' ? $admin_email : 'root@localhost';
$person->{'email'}           = $autoflow_admin_email;
$person->{'submitter_email'} = $autoflow_admin_email;

# ************* queue_setup_1 ***************

$php_queue_setup_1 = "{$php_base}/queue_setup_1.php";
$php_queue_setup_2 = "{$php_base}/queue_setup_2.php";
$php_queue_setup_3 = "{$php_base}/queue_setup_3.php";
echo "preparing to call $php_queue_setup_1\n";

## Resolve cluster, host_name, and queue before building $_SESSION
## so $_SESSION['gwhostid'] is populated with the actual host name.

$queue = "batch";
$host_name = '';

$global_config_file = $class_dir . "../global_config.php";
try {
    include_once( $global_config_file );
} catch ( Exception $e ) {
    echo "ERROR: including $global_config_file " . $e->getMessage() . "\n";
}

## Cluster errors are raised after the interactive check, since a WAIT stage needs no cluster.
$cluster_error = null;
$from_localhost = $cluster == "localhost";
if ( $from_localhost ) {
    ## $default_local_cluster in global_config.php names the LIMS host's cluster.
    $cluster = null;
    if ( isset( $default_local_cluster )
         && isset( $cluster_details[ $default_local_cluster ] ) ) {
        $cluster = $default_local_cluster;
    }
    if ( $cluster === null ) {
        $cluster_error = "cluster 'localhost' requires \$default_local_cluster to be set"
               . " to a cluster present in \$cluster_details;"
               . " run php ~us3/lims/database/utils/uslims_upgrade.php";
    }
    if ( isset( $cluster_details[$cluster] ) ) {
        $host_name = $cluster_details[$cluster]['name'];
        $queue     = $cluster_details[$cluster]['queue'] ?? 'batch';
    }
    echo "localhost cluster resolved to $cluster host_name $host_name queue $queue\n";
}
## A pool named directly, or reached as the site default through 'localhost', gets its stage key.
if ( $cluster !== null
           && isset( $cluster_details )
           && is_array( $cluster_details )
           && array_key_exists( $cluster, $cluster_details )
           && dispatch_is_pool_entry( $cluster_details[ $cluster ] ) ) {
    ## A pool stage is not resolved here: the driven _2.php page records the
    ## request for the dispatch queue (require_cluster.php, lib/dispatch_intake.php)
    ## and the dispatch worker submits it. A disabled pool refuses the stage.
    $metascheduler_pseudo_cluster = $cluster;
    if ( array_key_exists( 'active', $cluster_details[ $cluster ] ) && ! $cluster_details[ $cluster ][ 'active' ] ) {
        $cluster_error = "metascheduler '$cluster' is disabled (active=false)";
    }
    $host_name = $cluster_details[ $cluster ][ 'name' ] ?? $cluster;
    $queue     = $cluster_details[ $cluster ][ 'queue' ] ?? 'batch';
    ## The stage occurrence: a rerun of this stage is a new request, a retry of
    ## this one returns the original receipt.
    $stage_occurrence = 1;
    foreach ( $statusJson->{ 'processed' } ?? array() as $done ) {
        if ( isset( $done->{ is_string( $stage ) ? $stage : json_encode( $stage ) } ) ) {
            $stage_occurrence++;
        }
    }
    $dispatch_intake_key = "autoflow-$ID-" . substr( sha1( json_encode( $stage ) ), 0, 12 ) . "-$stage_occurrence";
    echo "metascheduler $cluster: the stage is queued for dispatch ($dispatch_intake_key)\n";
} elseif ( ! $from_localhost ) {
    if ( isset( $cluster_details )
         && is_array( $cluster_details )
         && array_key_exists( $cluster, $cluster_details )
         && array_key_exists( 'name', $cluster_details[ $cluster ] ) ) {
        $host_name = $cluster_details[ $cluster ][ 'name' ];
        if ( array_key_exists( 'queue', $cluster_details[ $cluster ] ) ) {
            $queue = $cluster_details[ $cluster ][ 'queue' ];
        }
        echo "cluster $cluster host_name $host_name queue $queue\n";
    } else {
        $cluster_error = "cluster '$cluster' not found or missing 'name' in cluster_details";
    }
}

$_SESSION = [];

$_SESSION[ 'id' ]              = $person->{'personID'};
$_SESSION[ 'loginID' ]         = $person->{'personID'};
$_SESSION[ 'firstname' ]       = $person->{'fname'};
$_SESSION[ 'lastname' ]        = $person->{'lname'};
$_SESSION[ 'phone' ]           = $person->{'phone'};
$_SESSION[ 'email' ]           = $person->{'email'};
$_SESSION[ 'submitter_email' ] = $person->{'email'};
$_SESSION[ 'userlevel' ]       = $person->{'userlevel'};
$_SESSION[ 'instance' ]        = $lims_db;
$_SESSION[ 'user_id' ]         = $person->{'fname'} . "_" . $person->{'lname'} . "_" . $person->{'personGUID'};
$_SESSION[ 'advancelevel' ]    = $person->{'advancelevel'};
$_SESSION[ 'clusterAuth' ]     = $clusterAuth;
$_SESSION[ 'gwhostid' ]        = $host_name;

## Read back by lib/dispatch_intake.php as the request's intake key: a
## top-level key, since the driven _1.php page reinitializes $_SESSION['cluster'].
if ( isset( $dispatch_intake_key ) ) {
    $_SESSION[ 'dispatch_intake_key' ] = $dispatch_intake_key;
}

echo "session now is:\n" . json_encode( $_SESSION, JSON_PRETTY_PRINT ) . "\n";

$_REQUEST = [];
$_REQUEST[ 'submitter_email' ] = $person->{'email'};
$_REQUEST[ 'expIDs' ]          = [ $rawdata->{'rawDataID'} ];
$_REQUEST[ 'cells' ]           = [ $rawdata->{'rawDataID'} . ":" . $rawdata->{ 'filename' } ];
$_REQUEST[ 'next' ]            = "Add to Queue";

$_POST = $_REQUEST;

echo "request/post now is:\n" . json_encode( $_REQUEST, JSON_PRETTY_PRINT ) . "\n";

function dump_it( $str ) {
   global $dumpfile, $gridctl_submission_failure_reason;
   ## Legacy dbinst reports this local tar failure only on stdout.
   ## Use its specific prefix to avoid treating scheduler output as a refusal.
   if ( empty( $gridctl_submission_failure_reason ) &&
        preg_match( '/(?:^|<br\s*\/?\s*>)(ERROR: file_writer: tar failed \(status \d+\) for [^\r\n]*)/m', $str, $match ) ) {
       $gridctl_submission_failure_reason = $match[1];
   }
   file_put_contents( $dumpfile, $str, FILE_APPEND );
   chmod( $dumpfile, 0640 );
   return true;
}

ob_start( "dump_it" );
include( $php_queue_setup_1 );
while (ob_get_level()) ob_end_flush();
check_cli_errors();

# ************* queue_setup_2 ***************

$_REQUEST[ 'save' ] = 'Save Queue Information';
$_POST = $_REQUEST;

echo "preparing to call $php_queue_setup_2\n";
echo "session now is:\n" . json_encode( $_SESSION, JSON_PRETTY_PRINT ) . "\n";
echo "request/post now is:\n" . json_encode( $_REQUEST, JSON_PRETTY_PRINT ) . "\n";
ob_start( "dump_it" );
include( $php_queue_setup_2 );
while (ob_get_level()) ob_end_flush();
check_cli_errors();

echo "queue is prepared\n";

# ************* process xml and determine job type and parameters ***************

if ( $stage == "PCSA" ) {
    $paramgroup = "p_pcsa";
} else {
    $paramgroup = "p_2dsa";
}

$jobkey = "job_" . strtolower( $stage );
$job_attributes = (object) [];

if ( !isset( $xmljson->{'analysis_profile'} ) ) {
    error( "analysis profile's xml does not contain an 'analysis_profile' key" );
}

if ( !isset( $xmljson->{'analysis_profile'}->{$paramgroup} ) ) {
    error( "analysis profile's xml does not contain an 'analysis_profile'->'$paramgroup' key" );
}

if ( !isset( $xmljson->{'analysis_profile'}->{$paramgroup}->{'channel_parms'} ) ) {
    error( "analysis profile's xml does not contain 'analysis_profile'->'channel_parms'" );
}

if ( is_array( $xmljson->{'analysis_profile'}->{$paramgroup}->{'channel_parms'} ) &&
     !count( $xmljson->{'analysis_profile'}->{$paramgroup}->{'channel_parms'} ) ) {
    error( "analysis profile's xml does not contain an 'analysis_profile'->'channel_parms' key with a nonzero size" );
}

if ( is_array( $xmljson->{'analysis_profile'}->{$paramgroup}->{'channel_parms'} ) ) {
    $channel_attributes = channel_settings( $xmljson->{'analysis_profile'}->{$paramgroup}->{'channel_parms'}, $autoflowanalysis->{'tripleName'} );
    if ( $channel_attributes === null ) {
        error( "the analysis profile's '$paramgroup' has no settings for " . $autoflowanalysis->{'tripleName'} . ", and its channels' settings differ" );
    }
    debug_json( "channel attributes", $channel_attributes );
} else {
    if ( !isset( $xmljson->{'analysis_profile'}->{$paramgroup}->{'channel_parms'}->{'@attributes'} ) ) {
        error( "analysis profile's xml's 'analysis_profile'->'$paramgroup'->'channel_parms'  does not contain '\@attributes'" );
    }
    $channel_attributes = $xmljson->{'analysis_profile'}->{$paramgroup}->{'channel_parms'}->{'@attributes'};
    debug_json( "channel attributes", $channel_attributes );
}

if ( $stage != "PCSA" ) {
    if ( !isset( $xmljson->{'analysis_profile'}->{$paramgroup}->{$jobkey} ) ) {
        error( "analysis profile's xml's 'analysis_profile'->'$paramgroup'->'$jobkey' is missing" );
    }
    if ( !isset( $xmljson->{'analysis_profile'}->{$paramgroup}->{$jobkey}->{'@attributes'} ) ) {
        error( "analysis profile's xml's 'analysis_profile'->'$paramgroup'->'$jobkey'->'\@attributes' is missing" );
    }
    $job_attributes = $xmljson->{'analysis_profile'}->{$paramgroup}->{$jobkey}->{'@attributes'};
    debug_json( "job attributes", $job_attributes );

    if ( isset( $job_attributes->{'interactive'} ) ) {
        $query  = "UPDATE {$lims_db}.{$submit_request_table_name} SET status='WAIT', statusMsg='Waiting for manual stage $stage to complete.' WHERE {$id_field} = {$ID}";
        $result = mysqli_query( $db_handle, $query );

        if ( !$result ) {
            write_logl( "$self: error updating table {$submit_request_table_name} {$id_field} {$ID} statusJson. query $query", 0 );
        } else {
            write_logl( "$self: {$submit_request_table_name} now interactive {$id_field} $ID stage " . json_encode( $stage ), 1 );
        }
        exit();
    }
}

if ( $cluster_error !== null ) {
    error( $cluster_error );
}

if ( $stage == "PCSA" ) {
    $conv_pcsa_keys = [
        "channel"              => "_ignore_"
        ,"curve_type"          => "_special_handling_"
        ,"x_type"              => "_special_handling_"
        ,"y_type"              => "_special_handling_"
        ,"z_type"              => "_special_handling_"
        ,"x_min"               => "x_min"
        ,"x_max"               => "x_max"
        ,"y_min"               => "y_min"
        ,"y_max"               => "y_max"
        ,"z_value"             => "z_value"
        ,"variations_count"    => "vars_count"
        ,"gridfit_iterations"  => "gfit_iterations"
        ,"curve_reso_points"   => "curves_points"
        ,"noise"               => "_ignore_"
        ,"regularization"      => "_special_handling_"
        ,"reg_alpha"           => "tikreg_alpha"
        ,"mc_iterations"       => "mc_iterations"
        ];

    $defaults_pcsa = [
        "curve_type"           => "IS"
        ,"solute_type"         => "013.skv"
        ,"x_min"               => "1"
        ,"x_max"               => "10"
        ,"y_min"               => "1"
        ,"y_max"               => "4"
        ,"z_value"             => "0"
        ,"vars_count"          => "10"
        ,"hl_vars_count"       => "100"
        ,"gfit_iterations"     => "3"
        ,"thr_deltr_ratio"     => "0.0001"
        ,"curves_points"       => "200"
        ,"tikreg_option"       => "0"
        ,"tikreg_alpha"        => "0.275"
        ,"mc_iterations"       => "1"
        ,"tinoise_option"      => "0"
        ,"rinoise_option"      => "0"
        ,"debug_level-value"   => "0"
        ,"debug_text-value"    => ""
        ,"simpoints-value"     => "200"
        ,"band_volume-value"   => "0.015"
        ,"radial_grid"         => "0"
        ,"time_grid"           => "1"
        ,"cluster"             => "{$host_name}:{$cluster}:{$queue}"
        ,"TIGRE"               => "Submit"
        ];

    $pcsa_curve_types  = [ "SL", "IS", "DS", "All", "HL", "2O" ];
    $pcsa_solute_types = [
        "s - f/f0 - vbar"  => "013.skv"
        ,"s - mw - vbar"   => "023.swv"
        ,"s - vbar - f/f0" => "031.svk"
        ,"s - vbar - mw"   => "032.svw"
        ,"s - D - vbar"    => "043.sdv"
        ,"f/f0 - s - vbar" => "103.ksv"
        ,"f/f0 - mw - vbar"=> "123.kwv"
        ,"f/f0 - vbar - mw"=> "132.kvw"
        ,"f/f0 - D - vbar" => "143.kdv"
        ,"mw - s - vbar"   => "203.wsv"
        ,"mw - f/f0 - vbar"=> "213.wkv"
        ,"mw - vbar - f/f0"=> "231.wvk"
        ,"mw - D - vbar"   => "243.wdv"
        ,"vbar - s - f/f0" => "301.vsk"
        ,"vbar - s - mw"   => "302.vsw"
        ,"vbar - f/f0 - mw"=> "312.vkv"
        ,"vbar - mw - f/f0"=> "321.vwk"
        ,"vbar - D - f/f0" => "341.vdv"
        ,"vbar - D - mw"   => "342.vdv"
        ,"D - s - vbar"    => "403.dsv"
        ,"D - k - vbar"    => "413.dkv"
        ,"D - mw - vbar"   => "423.dkv"
        ,"D - vbar - f/f0" => "431.dvk"
        ,"D - vbar - mw"   => "432.dvw"
        ];

    $_REQUEST = $defaults_pcsa;

    $all_attributes = (object) array_merge( (array) $channel_attributes, (array) $job_attributes );
    debug_json( "pcsa: all attributes", $all_attributes );

    $solute_types = [];

    foreach ( $all_attributes as $k => $v ) {
        if ( !isset( $conv_pcsa_keys[ $k ] ) ) {
            write_logl( "job attribute '$k' missing in conversion table, ignored" );
            continue;
        }
        $ku = $conv_pcsa_keys[ $k ];
        if ( $ku == '_ignore_' ) {
            continue;
        }
        if ( $ku != '_special_handling_' ) {
            $_REQUEST[ $ku ] = $v;
            continue;
        }
        if ( $k == 'curve_type' ) {
            if ( !in_array( $v, $pcsa_curve_types ) ) {
                error( "pcsa curve_type $v is not supported" );
            }
            $_REQUEST[ $k ] = $v;
            continue;
        }
        if ( $k == 'x_type' ||
             $k == 'y_type' ||
             $k == 'z_type' ) {
            $solute_types[ $k ] = $v;
            continue;
        }
        if ( $k == 'regularization' ) {
            if ( $v == "none" ) {
                $_REQUEST[ 'tikreg_option' ] = 0;
                continue;
            }
            if ( $v == "specified_alpha" ) {
                $_REQUEST[ 'tikreg_option' ] = 1;
                continue;
            }
            if ( $v == "auto_computed_alpha" ) {
                $_REQUEST[ 'tikreg_option' ] = 2;
                continue;
            }
            error( "pcsa: unknown/unsupported regularization option $v" );
        }
        error( "internal error: no special handling code for attribute '$k'" );
    }

    if ( !array_key_exists( "x_type", $solute_types ) ||
         !array_key_exists( "y_type", $solute_types ) ||
         !array_key_exists( "z_type", $solute_types ) ) {
        error( "pcsa: x_type, y_type & z_type are not all defined in the xml" );
    }

    $solute_type =
        $solute_types["x_type"] . " - " .
        $solute_types["y_type"] . " - " .
        $solute_types["z_type"];

    if ( !array_key_exists( $solute_type, $pcsa_solute_types ) ) {
        error( "pcsa: unknown solute_type '$solute_type'" );
    }

    $_REQUEST[ "solute_type" ] = $pcsa_solute_types[ $solute_type ];

    debug_json( "pcsa: \$_REQUEST", $_REQUEST );

    $_POST = $_REQUEST;

    $php_pcsa_1 = "{$php_base}/PCSA_1.php";
    $php_pcsa_2 = "{$php_base}/PCSA_2.php";

    echo "preparing to call $php_pcsa_1\n";
    echo "session now is:\n" . json_encode( $_SESSION, JSON_PRETTY_PRINT ) . "\n";
    echo "request/post now is:\n" . json_encode( $_REQUEST, JSON_PRETTY_PRINT ) . "\n";
    ob_start( "dump_it" );
    include( $php_pcsa_1 );
    while (ob_get_level()) ob_end_flush();
    check_cli_errors();

} else {
    $use_custom_grid = false;

    $conv_2dsa_keys = [
        "s_min"              => "s_value_min"
        ,"s_max"             => "s_value_max"
        ,"s_gridpoints"      => "s_grid_points"
        ,"k_min"             => "ff0_min"
        ,"k_max"             => "ff0_max"
        ,"k_gridpoints"      => "ff0_grid_points"
        ,"max_iterations"    => "_special_handling_"
        ,"mc_iterations"     => "mc_iterations"
        ,"noise"             => "_special_handling_"
        ,"channel"           => "_ignore_"
        ,"run"               => "_ignore_"
        ,"fit_mb_select"     => "fit_mb_select"
        ,"meniscus_range"    => "meniscus_range"
        ,"meniscus_points"   => "meniscus_points"
        ,"custom_grid_guid"  => "_special_handling_"
        ,"vary_vbar"         => "_ignore_"
        ,"constant_ff0"      => "_ignore_"
        ,"fit_range"         => "_ignore_"
        ,"grid_points"       => "_ignore_"
        ];

    $defaults_2dsa = [
        "s_value_min"        => "1",
        "s_value_max"        => "10",
        "s_grid_points"      => "64",
        "ff0_min"            => "1",
        "ff0_max"            => "4",
        "ff0_grid_points"    => "64",
        "mc_iterations"      => "1",
        "tinoise_option"     => "0",
        "rinoise_option"     => "0",
        "fit_mb_select"      => "0",
        "meniscus_range"     => "0.03",
        "meniscus_points"    => "11",
        "iterations_option"  => "0",
        "max_iterations"     => "10",
        "debug_level-value"  => "0",
        "debug_text-value"   => "",
        "simpoints-value"    => "200",
        "band_volume-value"  => "0.015",
        "radial_grid"        => "0",
        "time_grid"          => "1",
        "cluster"            => "{$host_name}:{$cluster}:{$queue}",
        "TIGRE"              => "Submit",
        "uniform_grid"       => "6"
        ];

    $_REQUEST = $defaults_2dsa;

    $all_attributes = (object) array_merge( (array) $channel_attributes, (array) $job_attributes );
    debug_json( "all attributes", $all_attributes );

    foreach ( $all_attributes as $k => $v ) {
        if ( !isset( $conv_2dsa_keys[ $k ] ) ) {
            write_logl( "job attribute '$k' missing in conversion table, ignored" );
            continue;
        }
        $ku = $conv_2dsa_keys[ $k ];
        if ( $ku == '_ignore_' ) {
            continue;
        }
        if ( $ku != '_special_handling_' ) {
            $_REQUEST[ $ku ] = $v;
            continue;
        }
        if ( $k == 'noise' ) {
            if ( $v == "(TI Noise)" ) {
                $_REQUEST[ 'tinoise_option' ] = "1";
                continue;
            }
            if ( $v == "(RI Noise)" ) {
                $_REQUEST[ 'rinoise_option' ] = "1";
                continue;
            }
            if ( $v == "(TI+RI Noise)" ) {
                $_REQUEST[ 'tinoise_option' ] = "1";
                $_REQUEST[ 'rinoise_option' ] = "1";
                continue;
            }
            error( "unknown '$k' value '$v'" );
        }
        if ( $k == 'max_iterations' ) {
            $_REQUEST[ $k ]                  = $v;
            $_REQUEST[ 'iterations_option' ] = "1";
            continue;
        }
        if ( $k == 'custom_grid_guid' ) {
            if ( empty( $v ) ) {
                continue;
            }
            if ( isset( $all_attributes->CG_modelID )
                 && !empty( $all_attributes->CG_modelID ) ) {
                $_REQUEST[ 'CG_modelID' ] = $all_attributes->CG_modelID;
                $use_custom_grid = true;
                continue;
            }
            error( "non empty '$k' is defined, but CG_modelID is not defined or is empty" );
        }
        error( "internal error: no special handling code for attribute '$k'" );
    }

    $_POST = $_REQUEST;

    if ( $use_custom_grid ) {
        $php_2dsa_1 = "{$php_base}/2DSA-CG_1.php";
        $php_2dsa_2 = "{$php_base}/2DSA-CG_2.php";
    } else {
        $php_2dsa_1 = "{$php_base}/2DSA_1.php";
        $php_2dsa_2 = "{$php_base}/2DSA_2.php";
    }

    echo "preparing to call $php_2dsa_1\n";
    echo "session now is:\n" . json_encode( $_SESSION, JSON_PRETTY_PRINT ) . "\n";
    echo "request/post now is:\n" . json_encode( $_REQUEST, JSON_PRETTY_PRINT ) . "\n";
    ob_start( "dump_it" );
    include( $php_2dsa_1 );
    while (ob_get_level()) ob_end_flush();
    check_cli_errors();
}
