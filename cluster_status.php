<?php

{};

$us3bin = exec( "ls -d ~us3/lims/bin" );
require_once __DIR__ . '/gridctl_bootstrap.php';
## The clusters, their on/off flag and where each one's status script is come from global_config.php.
include_once $class_dir . "../global_config.php";
require_once __DIR__ . '/cluster_probe.php';

$debug         = false;
$no_db_updates = false;

## Health probes are short control commands. A function so the test loader
## can extract it from this script.
function cluster_status_command_timeout_seconds() {
    return 120;
}

function debug_json( $msg, $json ) {
    global $debug;
    if ( !isset( $debug ) || !$debug ) {
        return;
    }

    fwrite( STDERR,  "$msg\n" );
    fwrite( STDERR, json_encode( $json, JSON_PRETTY_PRINT ) );
    fwrite( STDERR, "\n" );
}

function error_exit( $msg ) {
    global $self;
    fwrite( STDERR, "$self: $msg\nTerminating due to errors.\n" );
    exit(-1);
}

## What to run for one cluster: the entry's status script with its partition as the only argument.
## A remote entry names the script's path on the cluster in 'status_script', absolute or relative to the
## login's home. The host's own entry falls back to this checkout's status/slurm. Returns
## [ command, '' ], or [ '', the reason there is nothing to run ]. Pure.
function cluster_status_probe_command( array $entry, $local_script ) {
    $queue = trim( (string) ( $entry[ 'queue' ] ?? '' ) );
    if ( $queue === '' ) {
        return [ '', "it has no 'queue' (the partition to ask about)" ];
    }
    $script = trim( (string) ( $entry[ 'status_script' ] ?? '' ) );
    if ( $script === '' && remote_exec::localhost_flag( $entry[ 'localhost' ] ?? false ) ) {
        $script = $local_script;
    }
    if ( $script === '' ) {
        return [ '', "it has no 'status_script' (the path of gridctl's status/slurm on the cluster)" ];
    }
    return [ escapeshellarg( $script ) . ' ' . escapeshellarg( $queue ), '' ];
}

## The gfac.cluster_status rows of clusters that are not active in global_config.php: nothing refreshes
## them, and dbinst logs each as stale on every page load. $active_names are never dropped, and with none
## given nothing is, so an unreadable or empty list cannot clear the table. Pure.
function cluster_status_rows_to_drop( array $rows, array $active_names ) {
    if ( !$active_names ) {
        return [];
    }
    return array_values( array_diff( array_unique( $rows ), $active_names ) );
}

## The remote_exec for one cluster, built from its global_config.php entry. A function so a test can supply its own.
function cluster_status_remote( $clname ) {
    return cluster_probe_remote( $clname, 'write_log' );
}

## Run one cluster's probe through remote_exec, so its login, ssh port, host key policy, time budget and
## circuit breaker are the ones every other cluster call uses. Returns
## [ 'lines' => array, 'exit' => int, 'timed_out' => bool ].
function run_probe( $clname, $command, $seconds ) {
    global $debug;

    if ( isset( $debug ) && $debug ) {
        echo "$clname: $command\n";
    }

    $rx  = cluster_status_remote( $clname );
    ## A health probe sees a cluster recover, so it neither waits on nor feeds the circuit breaker, and it does not
    ## retry: its own warn then down ladder decides, and a hung cluster costs one time budget, not two.
    $res = $rx->run( $command, array( 'timeout' => (int) $seconds, 'label' => 'cluster status', 'breaker' => false, 'retries' => 0 ) );

    return array(
        'lines'     => array_values( array_map( 'trim', (array) ( $res[ 'stdout' ] ?? array() ) ) ),
        'exit'      => (int) ( $res[ 'exit_code' ] ?? 255 ),
        'timed_out' => ( $res[ 'class' ] ?? '' ) === remote_exec::TIMED_OUT,
    );
}

function run_cmd( $cmd, $die_if_exit = true, $array_result = false ) {
    global $debug;
    if ( isset( $debug ) && $debug ) {
        echo "$cmd\n";
    }
    exec( "$cmd 2>&1", $res, $res_code );
    if ( $die_if_exit && $res_code ) {
        error_exit( "shell command '$cmd' returned result:\n" . implode( "\n", $res ) . "\nand with exit status '$res_code'" );
    }
    if ( !$array_result ) {
        return implode( "\n", $res ) . "\n";
    }
    return $res;
}

$data = array();

local_status();

if ( $no_db_updates ) {
    error_exit( "no db updates set, so exiting now" );
}

$gfac_link = mysqli_connect( $dbhost, $guser, $gpasswd, $gDB );

if ( ! $gfac_link ) {
    error_exit( "Could not connect to DB $gDB" );
}

foreach ( $data as $item ) {
    update( $item[ 'cluster' ], $item[ 'queued' ], $item[ 'status' ], $item[ 'running' ] );
}
drop_inactive_rows();
mysqli_close( $gfac_link );

exit(0);

## Delete the rows of clusters global_config.php does not have active.

function drop_inactive_rows() {
    global $gfac_link, $cluster_details;

    $active = array_keys( array_filter( is_array( $cluster_details ?? null ) ? $cluster_details : array(),
                                         function ( $c ) { return is_array( $c ) && !empty( $c[ 'active' ] ); } ) );
    $result = mysqli_query( $gfac_link, "SELECT cluster FROM cluster_status" );
    if ( !$result ) {
        fwrite( STDERR, "cluster_status: could not read the status rows: " . mysqli_error( $gfac_link ) . "\n" );
        return;
    }
    $rows = array();
    while ( $row = mysqli_fetch_row( $result ) ) {
        $rows[] = $row[ 0 ];
    }
    $stmt = mysqli_prepare( $gfac_link, "DELETE FROM cluster_status WHERE cluster = ?" );
    if ( !$stmt ) {
        fwrite( STDERR, "cluster_status: could not prepare the status row delete: " . mysqli_error( $gfac_link ) . "\n" );
        return;
    }
    foreach ( cluster_status_rows_to_drop( $rows, $active ) as $name ) {
        mysqli_stmt_bind_param( $stmt, 's', $name );
        if ( !mysqli_stmt_execute( $stmt ) ) {
            fwrite( STDERR, "cluster_status: could not delete the status row of $name: " . mysqli_stmt_error( $stmt ) . "\n" );
        } else {
            echo "cluster_status: removed the status row of $name, which is not active\n";
        }
    }
    mysqli_stmt_close( $stmt );
}

## Put it in the DB

function update( $cluster, $queued, $status, $running ) {
    global $gfac_link;

## added time=CURRENT_TIMESTAMP() on updates since mariadb (10.3.28)
##   doesn't seem to honor the gfac.cluster_status.time on update current_timestamp()
    

## if we put a primary key on gfac.cluster_status.cluster we could use this
#    $query =
#        "INSERT INTO cluster_status SET"
#        . " cluster='$cluster'"
#        . " ,queued=$queued"
#        . " ,running=$running"
#        . " ,status='$status'"
#        . " ON DUPLICATE KEY UPDATE"
#        . " queued=$queued"
#        . " ,running=$running"
#        . " ,status='$status'"
#        . " ,time=CURRENT_TIMESTAMP()"
#        ;

## without the primary key on gfac.cluster_status.cluster, we have to do two mysql calls

    $query = "SELECT * FROM cluster_status WHERE cluster='$cluster'";
    $result = mysqli_query( $gfac_link, $query );

    if ( ! $result ) {
        error_exit( "Query failed $query - " .  mysqli_error( $gfac_link ) );
    }

    $rows = mysqli_num_rows( $result );

    if ( $rows == 0 ) { ## INSERT
        $query =
            "INSERT INTO cluster_status SET"
            . " cluster='$cluster'"
            . " ,queued=$queued"
            . " ,running=$running"
            . " ,status='$status'"
            ;
    } else {            ## UPDATE
        $query = 
            "UPDATE cluster_status SET"
            . " queued=$queued"
            . " ,running=$running"
            . " ,status='$status'"
            . " ,time=CURRENT_TIMESTAMP()"
            . " WHERE cluster='$cluster'"
            ;
    }
    
    $result = mysqli_query( $gfac_link, $query );

    if ( ! $result ) {
        ## Report and carry on, so one bad write does not skip the other clusters.
        fwrite( STDERR, "cluster_status: failed to record status for $cluster: "
                        . mysqli_error( $gfac_link ) . "\n" );
    }
}

## Get the status of every active cluster in global_config.php

function local_status() {
    global $data;
    global $cluster_details;
    global $self;

    foreach ( cluster_status_probed_entries( $cluster_details ?? null ) as $clname => $v ) {
        list( $command, $why ) = cluster_status_probe_command( $v, __DIR__ . '/status/slurm' );
        if ( $command === '' ) {
            ## Report and move on, not error_exit(): this ran before any row
            ## was written for any cluster, so one misconfigured entry greyed
            ## out every active cluster's web-tier status, not just its own.
            fwrite( STDERR, "cluster_status: cluster $clname is not probed: $why\n" );
            continue;
        }

        ## remote_exec throws on an entry it rejects (a bad ssh_host_key_policy, a removed key). That entry
        ## is skipped like one with no status_script; the other clusters still get their rows.
        try {
            $probe = run_probe( $clname, $command, cluster_status_command_timeout_seconds() );
        } catch ( Throwable $e ) {
            fwrite( STDERR, "cluster_status: cluster $clname is not probed: its entry is rejected: " . $e->getMessage() . "\n" );
            continue;
        }

        debug_json( "status for $clname", $probe );

        list( $sta, $run, $que ) = cluster_status_answer( $clname, $probe );

        ## Save cluster status values
        $a[ 'cluster' ] = $clname;
        $a[ 'status'  ] = $sta;
        $a[ 'running' ] = $run;
        $a[ 'queued'  ] = $que;

        $data[] = $a;

        echo "$self:  $clname  $que $run $sta\n";
    }
}

## The active entries to probe. A metascheduler pool has no queue of its own; its members are probed. Pure.
function cluster_status_probed_entries( $details ) {
    return array_filter( is_array( $details ) ? $details : array(), function ( $v ) {
        return is_array( $v ) && !empty( $v[ 'active' ] ) && !( isset( $v[ 'clusters' ] ) && is_array( $v[ 'clusters' ] ) );
    } );
}

## [ status, running, queued ] from one probe: its three lines, or what escalate_probe_failure() decides
## when there is no usable answer.
function cluster_status_answer( $clname, array $probe ) {
    $lines = $probe[ 'lines' ];
    if ( count( $lines ) != 3 || !is_numeric( $lines[ 1 ] ) || !is_numeric( $lines[ 2 ] ) ) {
        ## No usable answer; escalate_probe_failure() decides warn or down.
        return array( escalate_probe_failure( $clname, $probe ), 0, 0 );
    }
    if ( $lines[ 1 ] != intval( $lines[ 1 ] ) || $lines[ 2 ] != intval( $lines[ 2 ] ) ) {
        return array( 'down', 0, 0 );
    }
    return array( $lines[ 0 ], $lines[ 1 ], $lines[ 2 ] );
}

## Decide what a failed probe means: the first failure is 'warn' (one refused
## connection is routine on a shared cluster), a second in a row is 'down'.
## The previous status serves as the failure counter.
function escalate_probe_failure( $cluster, $probe ) {
    global $gfac_link;

    $why = $probe[ 'timed_out' ]
         ? "probe exceeded its time budget"
         : "probe exited {$probe['exit']} without a parseable answer";

    ## $gfac_link is opened after local_status() runs, so read the previous
    ## status through a short-lived connection of our own.
    $previous = previous_cluster_status( $cluster );

    if ( $previous === 'warn' || $previous === 'down' ) {
        write_log( "cluster_status: $cluster still failing ($why); marking down" );
        return 'down';
    }

    write_log( "cluster_status: $cluster $why; marking warn (will escalate if it fails again)" );

    return 'warn';
}

## Read a cluster's last recorded status, or '' if it has none.
function previous_cluster_status( $cluster ) {
    global $dbhost, $guser, $gpasswd, $gDB;

    $link = @mysqli_connect( $dbhost, $guser, $gpasswd, $gDB );

    if ( !$link ) {
        return '';
    }

    $query  = "SELECT status FROM cluster_status WHERE cluster='"
              . mysqli_real_escape_string( $link, $cluster ) . "'";
    $result = mysqli_query( $link, $query );
    $status = '';

    if ( $result && mysqli_num_rows( $result ) > 0 ) {
        list( $status ) = mysqli_fetch_array( $result );
    }

    mysqli_close( $link );

    return (string) $status;
}
