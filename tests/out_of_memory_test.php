<?php
## Run with: php tests/out_of_memory_test.php   (exits 1 on a failure)
## job_out_of_memory_line() against what Slurm and the C++ runtime write to a job's stderr when it
## runs out of memory, and against stderr that only looks close; job_fail_user_text() for an
## out-of-memory failure and for the other failures, whose text is unchanged.
if ( PHP_SAPI !== 'cli' ) {
   exit( 1 );
}
require_once dirname( __DIR__ ) . '/jobmonitor/cleanup.php';

$failed = 0;
$check  = function ( $what, $got, $want ) use ( &$failed )
{
   if ( $got === $want ) {
      echo "ok   $what\n";
      return;
   }
   echo "FAIL $what\n     got:  " . var_export( $got, true ) . "\n     want: " . var_export( $want, true ) . "\n";
   $failed = 1;
};

$srun      = 'srun: error: localhost: task 0: Out Of Memory';
$stepd     = 'slurmstepd: error: Detected 1 oom_kill event in StepId=5990.0. Some of the step tasks have been OOM Killed.';
$stepd_old = 'slurmstepd: error: Detected 1 oom-kill event(s) in step 5983.batch cgroup.'
           . ' Some of your processes may have been killed by the cgroup out-of-memory handler.';
$bad_alloc = "terminate called after throwing an instance of 'std::bad_alloc'";
$debug     = "Simulation cache: 2DSA 4096 MB per node in /dev/shm, recent; job memory limit 24000 MB\n"
           . "Simulation cache: room 634 MB for a predicted peak of 2000 MB\n"
           . "Simulation cache: emptied 3 times for lack of memory, freeing 512 MB\n"
           . "zoom level 2, roommates 0\n";
$mpich     = "===================================================================================\n"
           . "=   BAD TERMINATION OF ONE OF YOUR APPLICATION PROCESSES\n"
           . "=   PID 3324158 RUNNING AT localhost\n"
           . "=   EXIT CODE: 9\n";

$check( 'srun task line',                    job_out_of_memory_line( "$debug$srun\n" ), $srun );
$check( 'slurmstepd oom_kill line',          job_out_of_memory_line( "$debug$stepd\n" ), $stepd );
$check( 'slurmstepd older oom-kill line, cut', job_out_of_memory_line( $stepd_old ), substr( $stepd_old, 0, 147 ) . '...' );
$check( 'std::bad_alloc, first of several',  job_out_of_memory_line( "$bad_alloc\n  what():  std::bad_alloc\n$bad_alloc\n" ),
       $bad_alloc );
$check( 'first match wins',                  job_out_of_memory_line( "$stepd\n$srun\n" ), $stepd );
$check( 'CRLF endings and indentation',      job_out_of_memory_line( "x\r\n   $srun   \r\ny\r\n" ), $srun );
$check( 'debug lines with room and memory',  job_out_of_memory_line( $debug ), '' );
$check( 'a kill alone is not out of memory', job_out_of_memory_line( $mpich ), '' );
$check( 'empty stderr',                      job_out_of_memory_line( '' ), '' );
$check( 'null stderr',                       job_out_of_memory_line( null ), '' );

$long = 'srun: error: ' . str_repeat( 'n', 200 ) . ': task 0: Out Of Memory';
$cut  = job_out_of_memory_line( $long );
$check( 'a long line is cut to 150 characters', array( strlen( $cut ), substr( $cut, -3 ) ), array( 150, '...' ) );

$oom = job_out_of_memory_text( $srun );
$check( 'failure text',      $oom, "Out of memory: the job ended before it saved results (stderr: $srun)" );
$check( 'is out of memory',  array( job_fail_is_out_of_memory( $oom ), job_fail_is_out_of_memory( 'No results tarfile' ) ),
       array( true, false ) );
$advice = "   No results were saved. Resubmitting it unchanged will likely fail the same way. To use less memory:\n"
        . "   - add SimFloat=on,SimFloatNNLS=on to the job's Debug Text (Advanced Options when submitting):\n"
        . "     the simulations and the NNLS fit then use single precision, at some cost in precision;\n"
        . "   - in some cases, also add SimCache=off, which turns the simulation cache off;\n";
$fewer  = "   - run fewer jobs at the same time: the jobs on this server share its memory;\n";
$rest   = "   - make the analysis smaller (for example fewer scans or grid points);\n"
        . "   - or ask the site administrator about the memory available to jobs.\n";
$check( 'user text, out of memory at a Slurm limit (no fewer-jobs hint)',
       job_fail_user_text( $oom, false ), "$oom\n$advice$rest" );
$oom_alloc = job_out_of_memory_text( $bad_alloc );
$check( 'user text, std::bad_alloc (fewer-jobs hint)',
       job_fail_user_text( $oom_alloc, false ), "$oom_alloc\n$advice$fewer$rest" );
$check( 'user text, out of memory, admin told',
       substr( job_fail_user_text( $oom, true ), -46 ), "\n   The site administrator has been notified.\n" );
$check( 'user text, no results tarfile (unchanged)',
       job_fail_user_text( 'No results tarfile', false ),
       "No results tarfile\n   No results were saved. Resubmit the job if you still need it.\n" );
$check( 'user text, internal error (unchanged)',
       job_fail_user_text( "Bad query:\nSELECT 1\nlost", true ),
       "An internal error stopped its results from being saved.\n   No results were saved."
       . " Resubmit the job if you still need it.\n   The site administrator has been notified.\n" );

exit( $failed );
