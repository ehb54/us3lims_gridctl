<?php
/*
 * cleanup_job.php
 *
 * Functions for copying results and cleaning up the job tracking DB
 * after a Slurm job completes.
 *
 */

## Production resolves the installed us3 checkout. Tests may supply an explicit
## bin directory so this file can run from a controller checkout without a
## local us3 account; keep that override and fall back to this checkout when
## the appliance account is unavailable.
if ( !isset( $us3bin ) || $us3bin === '' ) {
   $us3bin = trim( (string) exec( "ls -d ~us3/lims/bin 2>/dev/null" ) );
}
if ( $us3bin === '' ) {
   $us3bin = dirname( __DIR__, 2 );
}
require_once dirname( __DIR__ ) . '/gridctl_bootstrap.php';
require_once dirname( __DIR__ ) . '/db_params.php';

$me              = 'cleanup_job.php';
$email_address   = '';
$queuestatus     = '';
$jobtype         = '';
$db              = '';
$job_dir         = null;   ## the job's directory on the cluster, for get_local_files()
$job_gfac_id     = null;   ## the monitored job's scheduler ID, set by resolve_and_cleanup_job()
$editXMLFilename = '';
$status          = '';

## Fallback for when listen-config.php did not define it.
if ( ! function_exists( 'write_logld' ) ) {
   function write_logld( $msg, $this_level = 0 ) {
      global $logging_level;
      global $self;
      if ( ! isset( $logging_level ) || $logging_level >= $this_level ) {
         write_log( ( isset( $self ) ? "$self: " : '' ) . $msg );
      }
   }
}

/**
 * Reopen the global $db_handle that job_machine()'s shim functions
 * (job_functions.php) read fresh on every call, so a retry after this point
 * reaches a live connection instead of reusing one a MariaDB restart
 * already killed. Best-effort: on failure, $db_handle is left exactly as
 * it was, so the caller's own retry still fails the same way and reports
 * it, instead of the failure being silently swallowed here.
 */
function reopen_global_db_handle( $dbhost, $user, $passwd )
{
   global $db_handle;

   $reconnected = @mysqli_connect( $dbhost, $user, $passwd );

   if ( $reconnected )
   {
      cleanup_job_bound_lock_wait( $reconnected );
      @mysqli_close( $db_handle );
      $db_handle = $reconnected;
   }
}

## Caps how long a single query here can sit on a row lock before failing
## with errno 1205. Without this, MariaDB's own
## default (50s) stacks with the finalizing write's own outer backoff
## (finalizing_retry_wait_schedule(), ~120s) and update_autoflow_status()'s
## inner retry (2 more attempts on a connection-class error, which 1205 is
## one of) -- a sustained lock measured at 23 minutes to finally land,
## after polling has already stopped and nothing else is watching this job.
## 5s is well short of the outer schedule's own shortest wait (2s already
## elapses between attempts), so a lock that is about to clear still gets
## caught by one of the many outer retries; this just stops any single
## attempt from eating the whole backoff budget sitting on one lock.
if ( ! function_exists( 'cleanup_job_bound_lock_wait' ) ) {
   function cleanup_job_bound_lock_wait( $handle )
   {
      @mysqli_query( $handle, 'SET SESSION innodb_lock_wait_timeout = 5' );
   }
}

## A thin wrapper around sleep(), so a test can define its own no-op version
## first (the way run-job-cleanup.php's harness already does for write_log()/
## update_autoflow_status()/mail_to_admin()) instead of actually waiting out
## the real ~120s backoff budget on every run that reaches this path.
if ( ! function_exists( 'cleanup_job_sleep' ) ) {
   function cleanup_job_sleep( $seconds )
   {
      sleep( $seconds );
   }
}

/**
 * Wait times, in seconds, for retrying the finalizing status write: doubles
 * from 2s, capped at 30s, stopping once the running total would reach or
 * pass a two-minute budget. (2, 4, 8, 16, 30, 30, 30) -- 7 attempts, ~120s
 * total -- replacing the old 2 retries, 2s apart (~4-6s total), which a real
 * MariaDB restart under load can outlast.
 */
function finalizing_retry_wait_schedule()
{
   $schedule = array();
   $elapsed  = 0;
   $wait     = 2;

   while ( $elapsed < 120 )
   {
      $schedule[] = $wait;
      $elapsed   += $wait;
      $wait       = min( 30, $wait * 2 );
   }

   return $schedule;
}

## $exec_cluster is the job's execution cluster when known; with the request it fixes which
## gfac.analysis row is this job's when other rows share its number, and it names the job's directories.
function job_cleanup( $us3_db, $reqID, $db_handle, $exec_cluster = '' )
{
   global $dbhost;
   global $user;
   global $passwd;
   global $db;
   global $job_dir;
   global $job_gfac_id;
   global $me;
   global $work;
   global $email_address;
   global $queuestatus;
   global $jobtype;
   global $editXMLFilename;
   global $submittime;
   global $endtime;
   global $status;
   global $stdout;
   global $requestID;
   global $us3util;

   $requestID = $reqID;
   $db = $us3_db;
   write_logld( "$me: debug db=$db; requestID=$requestID" );

   ## LIMS tables over their own connection as $user: the caller's $db_handle
   ## is a gfac-user handle, which has no rights on them.
   $us3_link = mysqli_connect( $dbhost, $user, $passwd, $us3_db );

   if ( ! $us3_link )
   {
      ## Retryable only for a connection-class reason (e.g. MariaDB at
      ## max_connections), which says nothing about whether the job
      ## finished. Anything else is a connection that will never succeed
      ## (bad credentials, unknown database) and must be treated as
      ## terminal, not retried forever.
      if ( db_error_is_connection_class( mysqli_connect_errno() ) )
      {
         write_logld( "$me: Could not connect to DB $dbhost : $us3_db - will retry" );
         return( 0 );
      }
      write_logld( "$me: Could not connect to DB $dbhost : $us3_db - permanent: "
                 . mysqli_connect_error() );
      update_autoflow_status( 'FAILED', "Internal error - cleanup could not connect to DB $us3_db" );
      return( -1 );
   }

   ## First get basic info for email messages
   $query  = "SELECT email, investigatorGUID, editXMLFilename FROM {$us3_db}.HPCAnalysisRequest " .
             "WHERE HPCAnalysisRequestID = ?";
   $result = db_params_query( $us3_link, $query, array( (int) $requestID ) );

   if ( ! $result )
   {
      ## Retryable only for a connection-class reason. Closing $us3_link
      ## before returning isn't needed for correctness -- PHP frees a
      ## function-local mysqli link when the function returns regardless --
      ## but costs nothing and makes the connection's lifetime here explicit.
      if ( db_error_is_connection_class( mysqli_errno( $us3_link ) ) )
      {
         write_logld( "$me: Bad query: $query - " . mysqli_error( $us3_link ) . " - will retry" );
         mysqli_close( $us3_link );
         return( 0 );
      }
      write_logld( "$me: Bad query: $query - " . mysqli_error( $us3_link ) . " - permanent" );
      mail_to_user( "fail", "Internal Error $requestID\n$query\n" . mysqli_error( $us3_link ) );
      update_autoflow_status( 'FAILED', "Internal error - query failed: $query" . mysqli_error( $us3_link ) );
      mysqli_close( $us3_link );
      return( -1 );
   }

   list( $email_address, $investigatorGUID, $editXMLFilename ) =  mysqli_fetch_array( $result );

   $query  = "SELECT personID FROM {$us3_db}.people " .
             "WHERE personGUID = ?";
   $result = db_params_query( $us3_link, $query, array( (string) $investigatorGUID ) );

   list( $personID ) = mysqli_fetch_array( $result );

   ## The monitored job's own result row: a request can have more than one, each with its own script
   ## and queue status (ultrascan-tickets#1422). A caller that names no job gets the request's rows.
   $job_named = $job_gfac_id !== null && (string) $job_gfac_id !== '';
   $job_args  = $job_named ? array( (string) $job_gfac_id ) : array();
   $job_of    = $job_named ? " and job $job_gfac_id" : '';

   $query  = "SELECT clusterName, submitTime, queueStatus, analType "            .
             "FROM {$us3_db}.HPCAnalysisRequest h, {$us3_db}.HPCAnalysisResult r "                   .
             "WHERE h.HPCAnalysisRequestID = ? "                          .
             "AND h.HPCAnalysisRequestID=r.HPCAnalysisRequestID" . ( $job_named ? " AND r.gfacID = ?" : '' );

   $result = db_params_query( $us3_link, $query, array_merge( array( (int) $requestID ), $job_args ) );

   if ( ! $result )
   {
      ## Retryable only for a connection-class reason, and closed for the
      ## same reason as the SELECT above.
      if ( db_error_is_connection_class( mysqli_errno( $us3_link ) ) )
      {
         write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) . " - will retry" );
         mysqli_close( $us3_link );
         return( 0 );
      }
      write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) . " - permanent" );
      update_autoflow_status( 'FAILED', "Internal error - query failed: $query" . mysqli_error( $us3_link ) );
      mysqli_close( $us3_link );
      return( -1 );
   }

   if ( mysqli_num_rows( $result ) == 0 )
   {
      write_logld( "$me: US3 Table error - No records for requestID: $requestID$job_of" );
      update_autoflow_status( 'FAILED', "US3 Table error - No recoreds for requestID: $requestID$job_of" );
      return( -1 );
   }

   list( $cluster, $submittime, $queuestatus, $jobtype ) = mysqli_fetch_array( $result );

   ## Get the scheduler job ID recorded for this request.
   ## jobfile: the job's script, whose "cd" line names the directory it ran in (ultrascan-tickets#1422).
   $query = "SELECT HPCAnalysisResultID, gfacID, endTime, jobfile FROM {$us3_db}.HPCAnalysisResult " .
            "WHERE HPCAnalysisRequestID = ?" . ( $job_named ? " AND gfacID = ?" : '' );

   $result = db_params_query( $us3_link, $query, array_merge( array( (int) $requestID ), $job_args ) );

   if ( ! $result )
   {
      ## A connection-class failure is not the same claim as "this request
      ## has no result row": it is retryable, not terminal. Anything else
      ## is a query that can never succeed. 0/-1 per
      ## resolve_and_cleanup_job()'s contract.
      if ( db_error_is_connection_class( mysqli_errno( $us3_link ) ) )
      {
         write_logld( "$me: Bad query: $query - " . mysqli_error( $us3_link ) . " - will retry" );
         mysqli_close( $us3_link );
         return( 0 );
      }
      write_logld( "$me: Bad query: $query - " . mysqli_error( $us3_link ) . " - permanent" );
      mail_to_user( "fail", "Internal Error $requestID\n$query\n" . mysqli_error( $us3_link ) );
      update_autoflow_status( 'FAILED', "Internal error - query failed: $query" . mysqli_error( $us3_link ) );
      mysqli_close( $us3_link );
      return( -1 );
   }

   list( $HPCAnalysisResultID, $gfacID, $endtime, $jobfile ) = mysqli_fetch_array( $result );

   ## The caller's connection already reaches the central job-tracking database.
   $row_sql = job_row_condition( $db_handle, $gfacID, $exec_cluster, $requestID );
   if ( $row_sql === null )
   {
      write_logld( "$me: could not tell which job-tracking record is $gfacID's - will retry" );
      return( 0 );
   }
   $query = "SELECT status, cluster, metaschedulerClusterExecuting, id, LENGTH(tarfile) FROM gfac.analysis " .
            "WHERE gfacID = ?" . $row_sql[ 'sql' ];
   $key   = job_key( $gfacID, $exec_cluster );

   $result = db_params_query( $db_handle, $query, array_merge( array( (string) $gfacID ), $row_sql[ 'args' ] ) );
   if ( ! $result )
   {
      ## Retryable only for a connection-class reason.
      if ( db_error_is_connection_class( mysqli_errno( $db_handle ) ) )
      {
         write_logld( "$me: Could not select job status for $gfacID - will retry" );
         return( 0 );
      }
      write_logld( "$me: Could not select job status for $gfacID - permanent: "
                 . mysqli_error( $db_handle ) );
      mail_to_user( "fail", "Could not select job status for $gfacID" );
      update_autoflow_status( 'FAILED', "Could not select job status for $gfacID" );
      return( -1 );
   }

   $num_rows = mysqli_num_rows( $result );
   if ( $num_rows == 0 )
   {
      ## Another worker already finished the cleanup and deleted the row.
      write_logld( "$me: analysis row for $gfacID already removed by a concurrent cleanup; nothing to do" );
      return( 1 );
   }
##else
##{
##write_logld( "$me:    db=$db; num_rows=$num_rows; queuestatus=$queuestatus" );
##}

   list( $status, $cluster, $metaschedulerClusterExecuting, $id, $stored_bytes ) = mysqli_fetch_array( $result );

   ## A metascheduler pseudo-cluster submission has no real sshport/workdir of
   ## its own to fetch results from; the dispatch worker's chosen real
   ## destination lives in metaschedulerClusterExecuting instead (see
   ## jobmonitor.php's own fetch above, queue_viewer.php, queuepos.php).
   if ( ! empty( $metaschedulerClusterExecuting ) )
   {
      $cluster = $metaschedulerClusterExecuting;
   }

   ## Stage the results into the job-tracking row. An unreachable cluster (-1)
   ## is retried until the ceiling, then the job is failed; -2 fails it now.
   $seen_file     = job_state_path( $db, $key, 'complete_seen' );
   $fetch_failure = '';

   ## Results already in the row aren't fetched and written again at each poll of a wait on this server.
   ## Other polls do fetch: a file can still be arriving at the login node when Slurm says the job ended.
   $fault_wait = job_state_path( $db, $key, 'local_fault_wait' );
   clearstatcache( true, $fault_wait );
   $job_dir = job_dir_from_script( $jobfile );   ## read by get_local_files(), like $db
   $fetched = (int) $stored_bytes > 0 && is_file( $fault_wait )
            ? 1 : get_local_files( $db_handle, $cluster, $requestID, $id, $gfacID, $key );

   if ( $fetched === JOB_FETCH_RETRY )
   {
      return( 0 );
   }

   if ( $fetched === JOB_FETCH_LOCAL_FAULT )
   {
      return ! empty( $GLOBALS[ 'job_fetch_fault' ] )
         ? job_local_fault_wait( $db, $key, $gfacID, $cluster, "its results could not be written to the job-tracking database", $GLOBALS[ 'job_fetch_fault' ] )
         : job_local_fault_wait( $db, $key, $gfacID, $cluster, "its results could not be stored under $work" );
   }

   if ( $fetched === -1 )
   {
      if ( cleanup_retry_unreachable( $seen_file ) )
      {
         write_logld( "$me: results for $gfacID not retrievable right now (cluster unreachable); will retry" );
         return( 0 );
      }

      $ceil          = cleanup_unreachable_ceiling();
      $fetch_failure = "Results could not be retrieved from $cluster";
      write_logld( "$me: results for $gfacID still not retrievable after $ceil s; failing the job" );
   }
   else if ( $fetched === -2 )
   {
      $fetch_failure = $GLOBALS[ 'job_fetch_failure' ] ?? "Results could not be staged from $cluster";
      write_logld( "$me: results for $gfacID cannot be staged; failing the job" );
   }

   $query = "SELECT id, stderr, stdout, tarfile FROM gfac.analysis " .
            "WHERE id = ?";

   $result = db_params_query( $db_handle, $query, array( (int) $id ) );

   if ( ! $result )
   {
      ## Retryable only for a connection-class reason.
      if ( db_error_is_connection_class( mysqli_errno( $db_handle ) ) )
      {
         write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $db_handle ) . " - will retry" );
         return( 0 );
      }
      write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $db_handle ) . " - permanent" );
      mail_to_user( "fail", "Internal error " . mysqli_error( $db_handle ) );
      update_autoflow_status( 'FAILED', "Internal error - query failed: $query" . mysqli_error( $db_handle ) );
      return( -1 );
   }

   $num_rows = mysqli_num_rows( $result );
   if ( $num_rows == 0 )
   {
      ## Another worker deleted the row between our two SELECTs.
      write_logld( "$me: analysis row for $gfacID removed by a concurrent cleanup mid-run; nothing to do" );
      return( 1 );
   }

   list( $analysisID, $stderr, $stdout, $tarfile ) = mysqli_fetch_array( $result );

   ## A job with no results is still finalized (stdout/stderr saved, tracking
   ## row deleted) and then failed at the tar step, so no worker retries it.
   ## Results stored on an earlier pass are good whatever the cluster answers now.
   $has_results = strlen( (string) $tarfile ) > 0;

   ## The row goes after the results are expanded, so a full disk is caught while the job can still wait.
   $staging = job_staging_dir( job_staging_root( $work, $db ), $key );
   $extract = array( 'class' => 'OK', 'detail' => '' );
   if ( $has_results && $staging !== null )
   {
      if ( ! job_staging_has_room( strlen( $tarfile ), job_staging_free_bytes( job_staging_root( $work, $db ) ) ) )
      {
         return job_local_fault_wait( $db, $key, $gfacID, $cluster, "not enough disk space under $work" );
      }
      clearstatcache();
      if ( ( ! is_dir( $staging ) && ! @mkdir( $staging, 0770, true ) ) || ! @chdir( $staging ) )
      {
         return job_local_fault_wait( $db, $key, $gfacID, $cluster, "could not enter a staging directory under $work" );
      }
      $extract = job_results_extract( $tarfile );
      if ( $extract[ 'class' ] === 'LOCAL' )
      {
         return job_local_fault_wait( $db, $key, $gfacID, $cluster, "could not expand its results under $work", $extract[ 'detail' ] );
      }
      @unlink( $fault_wait );
   }

   if ( $has_results )
   {  ## Log success at fetch attempt
      write_logld( "$me: Successful data fetch: $requestID $gfacID" );
   }
   else
   {  ## The fetch failed for good, or the cluster has no results tar.
      if ( $fetch_failure == '' )
         $fetch_failure = "No results tarfile";

      ## A job that ran out of memory says so in its stderr: name that cause to the
      ## user (mail, queue last message, GMP stage) in place of the missing tar.
      $oom_line = job_out_of_memory_line( $stderr );
      if ( $oom_line !== '' )
      {
         $fetch_failure = job_out_of_memory_text( $oom_line );
         update_queue_messages( $fetch_failure );
         update_db( $fetch_failure );
      }

      update_autoflow_status( 'FAILED', $oom_line !== '' ? $fetch_failure : "Failed data fetch" );
      write_logld( "$me: Failed data fetch: $requestID $gfacID"
                 . ( $oom_line !== '' ? " - out of memory: $oom_line" : '' ) );
   }

   ## Save queue messages for post-mortem analysis
   $query = "SELECT message, time FROM gfac.queue_messages " .
            "WHERE analysisID = ? " .
            "ORDER BY time ";
   $result = db_params_query( $db_handle, $query, array( (int) $analysisID ) );

   if ( ! $result )
   {
      ## Just log it and continue
      write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $db_handle ) );
   }

   $now = date( 'Y-m-d H:i:s' );
   $message_log = "US3 DB: $db\n" .
                  "RequestID: $requestID\n" .
                  "Job ID: $gfacID\n" .
                  "Processed: $now\n\n" .
                  "Queue Messages\n\n" ;

   global $global_complete_grace_seconds;

   ## No results means no 'Finished' message worth waiting for.
   $need_finish = ( $status == 'COMPLETE' && $has_results );

   ## us_mpi_analysis's own success line counts as the finish signal.
   if ( $need_finish && preg_match( "/^Us_Mpi_Analysis has finished successfully/m", $stdout ) )
      $need_finish = false;

   if ( mysqli_num_rows( $result ) > 0 )
   {
      while ( list( $message, $time ) = mysqli_fetch_array( $result ) )
      {
##write_logld( "$me: message=$message" );
         $message_log .= "$time $message\n";
         if ( preg_match( "/^Finished/i", $message ) )
            $need_finish = false;
      }

      if ( $need_finish )
      {  ## No 'Finished' message yet -- finalize anyway once enough time has
         ## passed since the job was first seen COMPLETE (local clock, so no
         ## skew between hosts).
         $grace   = isset( $global_complete_grace_seconds ) ? (int) $global_complete_grace_seconds : 600;
         $ceil    = cleanup_complete_ceiling();
         $elapsed = cleanup_pending_seconds( $seen_file );
         write_logld( "$me: complete-since: elapsed=$elapsed grace=$grace ceil=$ceil" );
         if ( $elapsed > $grace )
         {
            $need_finish = false;
         }
         if ( $elapsed > $ceil )
         {
            write_logld( "$me: complete ceiling ($ceil s) exceeded for $gfacID - forcing finalize" );
            $need_finish = false;
         }
      }
   }
   else
   {
      write_logld( "$me: No messages for analysisID=$analysisID ." );
      $need_finish = false;
   }

   if ( $need_finish )
   {
      write_logld( "$me: Cleanup has not yet found 'Finished' for $gfacID" );
      return( 0 );
   }

   ## Finalizing this job: drop the complete-seen marker.
   if ( is_file( $seen_file ) )
   {
      @unlink( $seen_file );
   }

   $query = "DELETE FROM gfac.queue_messages " .
            "WHERE analysisID = ? ";

   $result = db_params_query( $db_handle, $query, array( (int) $analysisID ) );

   if ( ! $result )
   {
      ## Just log it and continue
      write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $db_handle ) );
   }

   ## Save stdout, stderr, etc. for message log
   $query  = "SELECT stdout, stderr, status, queue_msg, autoflowAnalysisID FROM gfac.analysis " .
             "WHERE id = ? ";
   $result = db_params_query( $db_handle, $query, array( (int) $id ) );
   $autoflowAnalysisID = 0;
   try
   {
      ## What if this is too large?
      list( $stdout, $stderr, $status, $queue_msg, $autoflowAnalysisID ) = mysqli_fetch_array( $result );
   }
   catch ( Exception $e )
   {
      write_logld( "$me: stdout + stderr larger than 128M - $gfacID\n" . mysqli_error( $db_handle ) );
      ## Just go ahead and clean up
   }

   ## But let's allow for investigation of other large stdout and/or stderr
   if ( strlen( $stdout ) > 20480000 ||
        strlen( $stderr ) > 20480000 )
      write_logld( "$me: stdout + stderr larger than 20M - $gfacID\n" );

   $message_log .= "\n\n\nStdout Contents\n\n" .
                   $stdout .
                   "\n\n\nStderr Contents\n\n" .
                   $stderr .
                   "\n\n\nJob Status: $status\n" .
                   "Job Message: $queue_msg\n";

   ## only update status after all model records etc are written
   ## move to end (where we email the user)
   ## update_autoflow_status( $status, $queue_msg );

   ## From here to the final update_autoflow_status() the job has no gfac.analysis
   ## row, so nothing would restart a monitor for it. Record enough to close the
   ## stage out if this worker dies in that span; uslims_jobs.php --restart looks
   ## for these.
   cleanup_finalizing_begin( $us3_db, $gfacID, $autoflowAnalysisID, $requestID, $exec_cluster );

   ## Delete the completed central job-tracking records.
   $query = "DELETE from gfac.analysis WHERE id = ?";

   $result = db_params_query( $db_handle, $query, array( (int) $id ) );

   if ( ! $result )
   {
      ## Just log it and continue
      write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $db_handle ) );
   }
write_logld( "$me: job-tracking record deleted" );

   ## Write the accumulated message log to the LIMS submit directory (files
   ## there are deleted after 7 days).
   global $submit_dir;
   
   ## Get the request guid (LIMS submit dir name)
   $query  = "SELECT HPCAnalysisRequestGUID FROM {$us3_db}.HPCAnalysisRequest " .
             "WHERE HPCAnalysisRequestID = ? ";
   $result = db_params_query( $us3_link, $query, array( (int) $requestID ) );
   
   if ( ! $result )
   {
      write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
   }
   
   list( $requestGUID ) = mysqli_fetch_array( $result );
   $output_dir = "$submit_dir/$requestGUID";
write_logld( "$me: Output dir determined: $output_dir" );

   ## Try to create it if necessary, and write the file
   ## Let's use FILE_APPEND, in case this is the second time around and the 
   ##  job status was INSERTed, rather than UPDATEd
   if ( ! is_dir( $output_dir ) )
      mkdir( $output_dir, 0775, true );
   $message_filename = "$output_dir/$db-$requestID-messages.txt";
   file_put_contents( $message_filename, $message_log, FILE_APPEND );
  ## mysqli_close( $db_handle );
write_logld( "$me: *messages.txt written" );

   ## Update HPCAnalysisResult with the job's stdout/stderr.
   $query = "UPDATE {$us3_db}.HPCAnalysisResult SET stderr = ?, stdout = ? WHERE HPCAnalysisResultID = ?";
   $args  = array( (string) $stderr, (string) $stdout, (int) $HPCAnalysisResultID );

   $result = db_params_query( $us3_link, $query, $args );

   ## A lock-wait timeout or a killed session (1205, 1213, 2006) with MariaDB
   ## otherwise up usually clears within seconds. Reconnecting and retrying
   ## here catches that, instead of unconditionally leaving the finalizing
   ## marker for --restart: there is no cron, so that left the job sitting
   ## "running" until an operator happened to run it by hand, and --restart
   ## then closes a dead-worker marker out as FAILED without importing the
   ## results that are sitting right here waiting to be -- worse than just
   ## retrying a handful of seconds later.
   for ( $attempt = 1; ! $result && $attempt <= 3
       && db_error_is_connection_class( mysqli_errno( $us3_link ) ); $attempt++ )
   {
      write_logld( "$me: stdout/stderr write failed (" . mysqli_error( $us3_link )
                  . "), reconnecting and retrying, attempt $attempt" );
      sleep( 2 );
      $reconnected = @mysqli_connect( $dbhost, $user, $passwd, $us3_db );

      if ( $reconnected )
      {
         mysqli_close( $us3_link );
         $us3_link = $reconnected;
         $result   = db_params_query( $us3_link, $query, $args );
      }
   }

   if ( ! $result )
   {
      ## Still failing after the retries above. Only when MariaDB is
      ## genuinely unreachable -- not just this one link -- is the
      ## finalizing marker worth leaving for --restart: gfac.analysis is
      ## already deleted above, so this worker cannot retry via the live
      ## poll loop the way code earlier in this function does, and the
      ## marker is the only thing that lets --restart notice and close this
      ## out later. A connection-class error that persists while a fresh
      ## connection attempt succeeds is contention on this one query, not an
      ## outage, and is reported the same way every other write failure in
      ## this function already is.
      $still_unreachable = db_error_is_connection_class( mysqli_errno( $us3_link ) );

      if ( $still_unreachable )
      {
         $probe = @mysqli_connect( $dbhost, $user, $passwd, $us3_db );
         $still_unreachable = ! $probe;
         if ( $probe )
         {
            mysqli_close( $probe );
         }
      }

      if ( $still_unreachable )
      {
         write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link )
                     . " - connection-class and MariaDB still unreachable after retrying,"
                     . " leaving the finalizing marker for --restart" );
         return( CLEANUP_FINALIZING_INTERRUPTED );
      }
      update_autoflow_status( 'FAILED', "Could not insert data into HPCAnalysis" );
      write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
      mail_to_user( "fail", "Bad query:\n$query\n" . mysqli_error( $us3_link ) );
      return( -1 );
   }

   if ( ! $has_results )
   {
      ## No stage write here: the fetch failure above already set it to FAILED,
      ## before the row was deleted. A second write would report the same failure
      ## twice.
      mail_to_user( "fail", $fetch_failure );
      return( -1 );
   }

   ## Save the tarfile and expand it

   ## Shouldn't happen
   if ( ! is_dir( "$work" ) )
   {
      update_autoflow_status( 'FAILED', "$work directory does not exist" );
      write_logld( "$me: $work directory does not exist" );
      mail_to_user( "fail", "$work directory does not exist" );
      return( -1 );
   }

   ## This is the directory get_local_files() staged the fetched results into, so
   ## it must not be emptied here: a reused job ID is dealt with before the fetch,
   ## in job_staging_dir_prepare(). The id is still checked, since the path is
   ## composed from it.
   $staging = job_staging_dir( job_staging_root( $work, $db ), $key );

   clearstatcache();

   if ( $staging === null || ( ! is_dir( $staging ) && ! @mkdir( $staging, 0770, true ) )
        || ! @chdir( $staging ) )
   {
      update_autoflow_status( 'FAILED', "Could not create the work directory for the results" );
      write_logld( "$me: could not stage results for job id '$gfacID'" );
      mail_to_user( "fail", "Results could not be staged" );
      return( -1 );
   }

   ## Expanded before the row was deleted.
   if ( $extract[ 'class' ] !== 'OK' )
   {
      job_staging_dir_remove( $staging, $work );
      $output = $extract[ 'detail' ];

      update_autoflow_status( 'FAILED', "Bad output tarfile: $output" );
      write_logld( "$me: Bad output tarfile: $output" );
      mail_to_user( "fail", "Bad output file" );
      return( -1 );
   }
##write_logld( "$me: tar files extracted" );

   ## Explicit rather than jobmonitor.php's globals -- not because
   ## joblinkjson.php calls this (it doesn't; it only requires
   ## gridctl_bootstrap.php and runs its own query directly), but because
   ## job_cleanup() can be called from contexts other than jobmonitor.php's own main loop,
   ## where $GLOBALS['db_handle']/['us3_db']/['autoflowAnalysisID'] are not
   ## guaranteed to be set, so get_autoflow_type_id()'s global fallback
   ## (used only when called with no arguments, e.g. from jobmonitor.php
   ## itself) is not relied on here.
   $autoflow = get_autoflow_type_id( $us3_link, $us3_db, $autoflowAnalysisID );

   ## Insert the model files and noise files
   $files      = file( "analysis_files.txt", FILE_IGNORE_NEW_LINES );

   ## Before the first insert, so one bad iteration leaves nothing half imported.
   $invalid_fit = job_results_invalid_fit( (array) $files );
   if ( $invalid_fit !== null )
   {
      $no_fit = "The analysis produced no valid fit";
      write_logld( "$me: $no_fit: $invalid_fit" );
      update_autoflow_status( 'FAILED', $no_fit );
      mail_to_user( "fail", "$no_fit.", "$no_fit: " . implode( "\n", (array) $files ) );
      return( -1 );
   }
   $noiseIDs   = array();
   $modelGUIDs = array();
   $mrecsIDs   = array();
   $rmodlGUIDs = array();

   foreach ( $files as $file )
   {
      $split = explode( ";", $file );

      if ( count( $split ) > 1 )
      {
         list( $fn, $meniscus, $mc_iteration, $variance ) = explode( ";", $file );
      
         list( $other, $mc_iteration ) = explode( "=", $mc_iteration );
         list( $other, $variance     ) = explode( "=", $variance );
         list( $other, $meniscus     ) = explode( "=", $meniscus );
      }
      else
         $fn = $file;

      if ( preg_match( "/mdl.tmp$/", $fn ) )
         continue;

      if ( filesize( $fn ) < 100 )
      {
         update_autoflow_status( 'FAILED', "Internal error - $fn is invalid" );
         write_logld( "$me:fn is invalid $fn" );
         mail_to_user( "fail", "Internal error\n$fn is invalid" );
         return( -1 );
      }
##write_logld( "$me:  handling file: $fn" );

      if ( preg_match( "/^job_statistics\.xml$/", $fn ) ) ## Job statistics file
      {
         $xml         = file_get_contents( $fn );
         $statistics  = parse_xml( $xml, 'statistics' );
         $otherdata   = parse_xml( $xml, 'id' );

         $query = "UPDATE {$us3_db}.HPCAnalysisResult SET wallTime = ?, CPUTime = ?, CPUCount = ?, max_rss = ?,"
                . " startTime = ?, endTime = ?, mgroupcount = ? WHERE HPCAnalysisResultID = ?";
         $result = db_params_query( $us3_link, $query, array(
                      (string) $statistics['walltime'], (string) $statistics['cputime'], (string) $statistics['cpucount'],
                      (string) $statistics['maxmemory'], (string) $otherdata['starttime'], (string) $otherdata['endtime'],
                      (string) $otherdata['groupcount'], (int) $HPCAnalysisResultID ) );

         if ( ! $result )
         {
            write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
         }

         file_put_contents( "$output_dir/$fn", $xml );    ## Copy to submit dir
         $file_type = "job_stats";
##write_logld( "$me:   job_statistics file updated in Result and written" );

      }

      else if ( preg_match( "/\.noise/", $fn ) > 0 ) ## It's a noise file
      {
         $xml        = file_get_contents( $fn );
         $noise_data = parse_xml( $xml, "noise" );
         $type       = ( $noise_data[ 'type' ] == "ri" ) ? "ri_noise" : "ti_noise";
         $desc       = $noise_data[ 'description' ];
         $modelGUID  = $noise_data[ 'modelGUID' ];
         $noiseGUID  = $noise_data[ 'noiseGUID' ];
         $editGUID   = '00000000-0000-0000-0000-000000000000';
         if ( isset( $model_data[ 'editGUID' ] ) )
            $editGUID   = $model_data[ 'editGUID' ];

         $query = "INSERT INTO {$us3_db}.noise SET noiseGUID = ?, modelGUID = ?,"
                . " editedDataID = (SELECT editedDataID FROM {$us3_db}.editedData WHERE editGUID = ?),"
                . " modelID=1, noiseType = ?, description = ?, xml = ?";

         ## Add later after all files are processed: editDataID, modelID

         $result = db_params_query( $us3_link, $query, array( (string) $noiseGUID, (string) $modelGUID,
                      (string) $editGUID, $type, (string) $desc, (string) $xml ) );

         if ( ! $result )
         {
            write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
            mail_to_user( "fail", "Internal error\n$query\n" . mysqli_error( $us3_link ) );
            update_autoflow_status( 'FAILED', "Internal error - bad query $query " . mysqli_error( $us3_link ) );
            return( -1 );
         }

         $id        = mysqli_insert_id( $us3_link );
         $file_type = "noise";
         $noiseIDs[] = $id;

         ## Keep track of modelGUIDs for later, when we replace them
         $modelGUIDs[ $id ] = $modelGUID;
##write_logld( "$me:   noise file inserted into DB : id=$id  modelGUID=$modelGUID" );
         
      }

      else if ( preg_match( "/\.mrecs/", $fn ) > 0 )  ## It's an mrecs file
      {
         $xml         = file_get_contents( $fn );
         $mrecs_data  = parse_xml( $xml, "modelrecords" );
         $desc        = $mrecs_data[ 'description' ];
         $editGUID    = $mrecs_data[ 'editGUID' ];
write_logld( "$me:   mrecs file editGUID=$editGUID" );
         if ( strlen( $editGUID ) < 36 )
            $editGUID    = "12345678-0123-5678-0123-567890123456";
         $mrecGUID    = $mrecs_data[ 'mrecGUID' ];
         $modelGUID   = $mrecs_data[ 'modelGUID' ];

         $query = "INSERT INTO {$us3_db}.pcsa_modelrecs SET"
                . " editedDataID = (SELECT editedDataID FROM {$us3_db}.editedData WHERE editGUID = ?),"
                . " modelID=0, mrecsGUID = ?, description = ?, xml = ?";

         ## Add later after all files are processed: editDataID, modelID

         $result = db_params_query( $us3_link, $query, array( (string) $editGUID, (string) $mrecGUID,
                      (string) $desc, (string) $xml ) );

         if ( ! $result )
         {
            write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
            mail_to_user( "fail", "Internal error\n$query\n" . mysqli_error( $us3_link ) );
            update_autoflow_status( 'FAILED', "Internal error - bad query $query " . mysqli_error( $us3_link ) );
            return( -1 );
         }

         $id         = mysqli_insert_id( $us3_link );
         $file_type  = "mrecs";
         $mrecsIDs[] = $id;

         ## update_autoflow_models( $id, $modelGUID, $editGUID );

         ## Keep track of modelGUIDs for later, when we replace them
         $rmodlGUIDs[ $id ] = $modelGUID;
##write_logld( "$me:   mrecs file inserted into DB : id=$id" );
      }

      else if ( preg_match( "/\.model/", $fn ) > 0 ) ## It's a model file
      {
         $xml         = file_get_contents( $fn );
         $model_data  = parse_xml( $xml, "model" );
         $description = $model_data[ 'description' ];
         $modelGUID   = $model_data[ 'modelGUID' ];
         $editGUID    = $model_data[ 'editGUID' ];

         ## A superglobal model has the nil editGUID; link it to the request's
         ## primary edited file, since model needs an editedDataID.
         if ( $editGUID == '00000000-0000-0000-0000-000000000000' )
         {
            $edited_data_selector =
               "(SELECT editedDataID FROM {$us3_db}.editedData " .
               "WHERE filename = ? ORDER BY editedDataID LIMIT 1)";
            $edited_data_arg      = (string) $editXMLFilename;
         }
         else
         {
            $edited_data_selector =
               "(SELECT editedDataID FROM {$us3_db}.editedData " .
               "WHERE editGUID = ?)";
            $edited_data_arg      = (string) $editGUID;
         }

         if ( $mc_iteration > 1 )
         {
##write_logld( "$me:   MODELUpd: mc_iteration=$mc_iteration" );
            $miter       = sprintf( "_mcN%03d", $mc_iteration );
##write_logld( "$me:   MODELUpd: miter=$miter" );
##write_logld( "$me:   MODELUpd: I:description=$description" );
            $description = preg_replace( "/_mc[0-9]+/", $miter, $description );
write_logld( "$me:   MODELUpd: O:description=$description" );
         }

         $query = "INSERT INTO {$us3_db}.model SET modelGUID = ?, editedDataID = $edited_data_selector,"
                . " description = ?, MCIteration = ?, meniscus = ?, variance = ?, xml = ?";

         $result = db_params_query( $us3_link, $query, array( (string) $modelGUID, $edited_data_arg,
                      (string) $description, (string) $mc_iteration, (string) $meniscus, (string) $variance, (string) $xml ) );

         if ( ! $result )
         {
            write_logld( "$me: Bad query:\n$query " . mysqli_error( $us3_link ) );
            mail_to_user( "fail", "Internal error\n$query\n" . mysqli_error( $us3_link ) );
            update_autoflow_status( 'FAILED', "Internal error - bad query $query " . mysqli_error( $us3_link ) );
            return( -1 );
         }

         $modelID   = mysqli_insert_id( $us3_link );
         $id        = $modelID;
         $file_type = "model";

         update_autoflow_models( $us3_link, $us3_db, $autoflowAnalysisID, $autoflow, $modelID, $modelGUID, $editGUID );

         $query = "INSERT INTO {$us3_db}.modelPerson SET modelID = ?, personID = ?";
         $result = db_params_query( $us3_link, $query, array( (int) $modelID, $personID ) );
##write_logld( "$me:   model file inserted into DB : id=$id" );
      }

      $query = "INSERT INTO {$us3_db}.HPCAnalysisResultData SET "       .
               "HPCAnalysisResultID = ?, HPCAnalysisResultType = ?, resultID = ?";

      $result = db_params_query( $us3_link, $query, array( (int) $HPCAnalysisResultID, (string) $file_type, (int) $id ) );

      if ( ! $result )
      {
         write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
         mail_to_user( "fail", "Internal error\n$query\n" . mysqli_error( $us3_link ) );
         update_autoflow_status( 'FAILED', "Internal error - bad query $query " . mysqli_error( $us3_link ) );
         return( -1 );
      }
##write_logld( "$me:    ResultData updated : file_type=$file_type" );
   }

   ## Now fix up noise entries
   ## For noise files, there is, at most two: ti_noise and ri_noise
   ## In this case there will only be one modelID

   foreach ( $noiseIDs as $noiseID )
   {
      $modelGUID = $modelGUIDs[ $noiseID ];
      $query = "UPDATE {$us3_db}.noise SET "                                                 .
               "editedDataID = (SELECT editedDataID FROM {$us3_db}.model WHERE modelGUID = ?), " .
               "modelID = (SELECT modelID FROM {$us3_db}.model WHERE modelGUID = ?) "          .
               "WHERE noiseID = ?";

      $result = db_params_query( $us3_link, $query, array( (string) $modelGUID, (string) $modelGUID, (int) $noiseID ) );

      if ( ! $result )
      {
         write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
         mail_to_user( "fail", "Bad query\n$query\n" . mysqli_error( $us3_link ) );
         update_autoflow_status( 'FAILED', "Internal error - bad query $query " . mysqli_error( $us3_link ) );
         return( -1 );
      }
##write_logld( "$me:     noise entry updated : noiseID=$noiseID" );
   }
##write_logld( "$me:     noise entries updated" );

   ## Now possibly fix up mrecs entries

   foreach ( $mrecsIDs as $mrecsID )
   {
      $modelGUID = $rmodlGUIDs[ $mrecsID ];
      $query = "UPDATE {$us3_db}.pcsa_modelrecs SET "                                                 .
               "modelID = (SELECT modelID FROM {$us3_db}.model WHERE modelGUID = ?) "          .
               "WHERE mrecsID = ?";

      $result = db_params_query( $us3_link, $query, array( (string) $modelGUID, (int) $mrecsID ) );

      if ( ! $result )
      {
         write_logld( "$me: Bad query:\n$query\n" . mysqli_error( $us3_link ) );
         mail_to_user( "fail", "Bad query\n$query\n" . mysqli_error( $us3_link ) );
         update_autoflow_status( 'FAILED', "Internal error - bad query $query " . mysqli_error( $us3_link ) );
         return( -1 );
      }
##write_logld( "$me:     mrecs entry updated : mrecsID=$mrecsID" );
   }
##write_logld( "$me:     mrecs entries updated" );

   ## Copy results to LIMS submit directory (files there are deleted after 7 days)
   global $submit_dir; ## LIMS submit files dir

   ## $requestGUID was already fetched above; reuse it here.
   chdir( "$submit_dir/$requestGUID" );
   $f = fopen( "analysis.tar", "w" );
   fwrite( $f, $tarfile );
   fclose( $f );

   chdir ( $work );

##   mysqli_close( $db_handle );

   ## Set the final status now that all model records are written, then notify the user.
   ##
   ## The job has already succeeded by this point -- results are imported,
   ## model records are fixed up -- so a failure writing this one status
   ## flag is not a job failure. It is retried a couple of times for the
   ## same lock-wait/killed-session reasons as the write above, and if it
   ## still will not land, the user still gets the success mail they are
   ## owed and the function still reports success: returning
   ## CLEANUP_FINALIZING_INTERRUPTED here (as the write above does) would be
   ## wrong, not just unhelpful -- the caller's close-out for that marks the
   ## job FAILED with results never imported, which is false; the results
   ## are sitting right here, imported. What is actually true is narrower:
   ## autoflowAnalysis's status column did not get the final word, so the
   ## stage can stay "running" with nothing left to move it, silently,
   ## unless an admin is told to go fix it by hand.
   ##
   ## Leave a status-pending marker before even the first attempt below, not
   ## only once it has already failed: a process killed while that first
   ## write is still in flight used to leave no marker at all for --restart
   ## to find -- the same gap this marker exists to
   ## close, just one write earlier. Resolved to final column values up
   ## front (job_status.php's maps are not available to dbutils), same as
   ## job_state_machine's own update_autoflow_status()/
   ## update_hpc_analysis_result_status() resolve them. Costs one cheap
   ## local file write/unlink pair on the normal path, where the first
   ## attempt lands and the marker is cleared immediately below.
   $normalised = job_status_normalise( $status );
   cleanup_status_pending_begin( $us3_db, $gfacID, $autoflowAnalysisID, $requestID,
      $normalised !== null ? stage_status_from_job( $normalised ) : null,
      $normalised !== null ? queue_status_from_job( $normalised ) : null,
      $queue_msg, $exec_cluster );

   ## Bounded here, immediately before the first finalizing write, not on
   ## the connection as a whole: open_db_or_retry() used to set this same
   ## 5s bound once at connection-open time, which meant it sat on every
   ## routine poll query for the rest of the job's monitored life, not just
   ## this write -- harmless in practice (a poll essentially
   ## never contends for this lock), but the wrong place to express what is
   ## actually a finalizing-write concern. global, not the function's own
   ## $db_handle parameter: update_autoflow_status() reads job_machine()'s
   ## global $db_handle fresh on every call, which is what this has to bind.
   global $db_handle;
   cleanup_job_bound_lock_wait( $db_handle );

   $status_recorded = update_autoflow_status( $status, $queue_msg );

   ## update_autoflow_status()'s own link comes from job_machine()'s global
   ## $db_handle, read fresh on every call -- but, unlike the write above,
   ## nothing here reopens it. jobmonitor.php's own open_db_or_retry()/
   ## mysqli_ping() cycle is what normally recovers a dropped connection,
   ## and it only runs at the top of the main poll loop, which has already
   ## exited by the time this finalizing write runs: a MariaDB restart
   ## between the last poll and here left every retry below reusing the
   ## same dead handle forever ("MySQL server has gone away" nine times
   ## running, confirmed). Reconnecting before each retry, exactly as the
   ## write above does for its own link, is what lets this one actually
   ## recover from the same kind of outage.
   ##
   ## Doubling backoff over about two minutes, not 2 retries 2s apart: the
   ## old budget (~4-6s total) only covered a MariaDB restart that happened
   ## to land within about 4s on an autoflow job, 3s on a non-autoflow one
   ## -- shorter than a real restart under load can
   ## take. finalizing_retry_wait_schedule() is the pure sequence, kept
   ## separate so a test can assert its shape without a live DB.
   foreach ( finalizing_retry_wait_schedule() as $wait )
   {
      if ( $status_recorded )
      {
         break;
      }

      cleanup_job_sleep( $wait );

      reopen_global_db_handle( $dbhost, $user, $passwd );

      $status_recorded = update_autoflow_status( $status, $queue_msg );
   }

   if ( $status_recorded )
   {
      cleanup_status_pending_end( $us3_db, $gfacID, $exec_cluster );
   }
   else
   {
      write_logld( "$me: update_autoflow_status() did not land for Job ID $gfacID"
                  . " after retrying; the job itself completed. Left a status-pending"
                  . " marker for the next uslims_jobs.php --restart to close out." );
      ## Names both tables now: update_autoflow_status()'s own return value
      ## folds in update_hpc_analysis_result_status()'s result, so this can
      ## be the only write that failed on a non-autoflow (DMGA/GA) job,
      ## which has no autoflowAnalysis row to point at in the first place.
      ##
      ## Spells out the exact command, not just "will retry automatically":
      ## there is no cron running --restart on its
      ## own, so a mail implying it happens by itself just left an admin
      ## waiting on nothing. Results are already imported either way --
      ## --restart only needs to run once to close the marker out; it is
      ## not itself destructive to run again if nothing is pending.
      ##
      ## Prints a runnable command, not just the bare filename:
      ## "uslims_jobs.php --restart" has no path and no
      ## interpreter in front of it, and the file itself is 0644, so typed
      ## as written it is "command not found", same class of bug as the
      ## earlier services.php remedy.
      $restart = "php " . escapeshellarg( "$us3util/uslims_jobs.php" ) . " --restart";
      mail_to_admin( "fail", "update_autoflow_status() did not land for Job ID $gfacID"
                   . " (requestID=$requestID, status=$status) after retrying. The job itself"
                   . " completed and the user has been notified; results are already imported."
                   . " A status-pending marker was left for this job. Run"
                   . " '$restart' to close it out -- this does not happen on"
                   . " its own, nothing is scheduled to run it automatically. If it is still"
                   . " stuck after that, the autoflowAnalysis and/or HPCAnalysisResult status"
                   . " column may need to be corrected by hand." );
   }

   mail_to_user( "success", "" );

   return 1;
}

## The autoflow stage type and autoflowID for an autoflowAnalysis request, or
## null. With no arguments it uses jobmonitor.php's globals.
function get_autoflow_type_id( $link = null, $us3_db = null, $autoflowAnalysisID = null ) {
    if ( $link === null ) {
        $link               = $GLOBALS[ 'db_handle' ];
        $us3_db             = $GLOBALS[ 'us3_db' ];
        $autoflowAnalysisID = $GLOBALS[ 'autoflowAnalysisID' ];
    }

    write_logld( "get_autoflow_type() id $autoflowAnalysisID" );

    if ( $autoflowAnalysisID <= 0 ) {
        write_logld( "get_autoflow_type() ignored, no id" );
        return null;
    }

    $query = "SELECT statusJson,autoflowID from {$us3_db}.autoflowAnalysis where requestID = ?";

    $result = db_params_query( $link, $query, array( (int) $autoflowAnalysisID ) );

    if ( ! $result ) {
        write_logld( "Bad query:\n$query\n" . mysqli_error( $link ) );
        return null;
    }

    $obj = mysqli_fetch_object( $result );

    if ( ! $obj ) {
        write_logld( "get_autoflow_type() no autoflowAnalysis row $autoflowAnalysisID" );
        return null;
    }

    $statusJson = json_decode( $obj->statusJson );
    debug_json( "statusJson", $statusJson );
    $tag = is_object( $statusJson ) && isset( $statusJson->submitted ) ? $statusJson->submitted : "unknown";
    debug_json( "tag", $tag );
    return
        (object) [
         "type" => $tag
         ,"autoflowID" => $obj->autoflowID
        ];
}

## Record a stage's model in autoflowModelsLink. $autoflow is what
## get_autoflow_type_id() returned for $autoflowAnalysisID.
function update_autoflow_models( $link, $us3_db, $autoflowAnalysisID, $autoflow, $modelID, $modelGUID, $editGUID ) {
    write_logld( "update_autoflow_models() id $autoflowAnalysisID model $modelID modelGUID $modelGUID editGUID $editGUID" );

    if ( $autoflowAnalysisID <= 0 || ! $autoflow ) {
        write_logld( "update_autoflow_models() ignored, no autoflow request" );
        return;
    }

    $autoflowType = $autoflow->type;
    $autoflowID   = $autoflow->autoflowID;

    ## get editeddataID for editGUID

    $query = "SELECT editedDataID FROM {$us3_db}.editedData WHERE editGUID = ?";

    $result = db_params_query( $link, $query, array( (string) $editGUID ) );

    if ( ! $result ) {
        write_logld( "Bad query:\n$query\n" . mysqli_error( $link ) );
        return;
    }

    if ( $result->num_rows != 1 ) {
        write_logld( "unexpected $result->num_rows results returned for $query\n" );
        return;
    }
        
    $obj = mysqli_fetch_object( $result );
    debug_json( "edited data", $obj );
    $editedDataID = $obj->editedDataID;

    ## get current autoflowModelsLink

    $query = "SELECT modelsDesc from {$us3_db}.autoflowModelsLink where autoflowAnalysisID = ?";

    $result = db_params_query( $link, $query, array( (int) $autoflowAnalysisID ) );

    if ( ! $result ) {
        write_logld( "Bad query:\n$query\n" . mysqli_error( $link ) );
        return;
    }

    $descJson = (object)[];

    if ( $result->num_rows ) {
        $obj = mysqli_fetch_object( $result );
        $descJson = json_decode( $obj->modelsDesc );
    }

    debug_json( "starting descJson", $descJson );
    if ( !isset( $descJson->{$autoflowType} ) ) {
        $descJson->{$autoflowType} = [];
    }
    $descJson->{$autoflowType}[] =
        [
         "modelID"       => "$modelID"
         ,"modelGUID"    => "$modelGUID"
         ,"editeddataID" => "$editedDataID"
        ];
         
    debug_json( "ending descJson", $descJson );
    $desc_json = json_encode( $descJson );

    if ( $result->num_rows ) {
        ## update
        $query = "UPDATE {$us3_db}.autoflowModelsLink set modelsDesc = ? where autoflowAnalysisID = ?";
        $args  = array( $desc_json, (int) $autoflowAnalysisID );
    } else {
        ## insert
        $query = "INSERT INTO {$us3_db}.autoflowModelsLink set autoflowAnalysisID = ?, modelsDesc = ?, autoflowID = ?";
        $args  = array( (int) $autoflowAnalysisID, $desc_json, (int) $autoflowID );
    }

    $result = db_params_query( $link, $query, $args );

    if ( ! $result ) {
        write_logld( "Bad query:\n$query\n" . mysqli_error( $link ) );
        return;
    }

}
