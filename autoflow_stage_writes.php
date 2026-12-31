<?php
## autoflowAnalysis stage writes that apply only to the row as it was read (ultrascan-tickets#1357):
## each names the rowVersion read with the row, so a change made since, such as a desktop cancel,
## is kept and the row is read again on the next poll. No run lock: these are single-row changes.

## The columns autoflowAnalysisHistory shares with autoflowAnalysis. The row-version columns are
## the history row's own.
const AUTOFLOW_HISTORY_COLUMNS = 'requestID, tripleName, clusterDefault, filename, aprofileGUID, invID,'
   . ' currentGfacID, currentHPCARID, statusJson, status, statusMsg, nextWaitStatus, nextWaitStatusMsg,'
   . ' stageSubmitTime, createTime, updateTime, createUser, updateUser, autoflowID';

## The last failed statement's error, for the caller's log.
$autoflow_stage_error = '';

## Runs a statement, returning false rather than throwing whatever the link's report mode.
function autoflow_stage_query( $link, $sql )
{
   try
   {
      $res = mysqli_query( $link, $sql );
      if ( ! $res )
         $GLOBALS[ 'autoflow_stage_error' ] = mysqli_error( $link );
      return $res;
   }
   catch ( mysqli_sql_exception $e )
   {
      $GLOBALS[ 'autoflow_stage_error' ] = $e->getMessage();
      return false;
   }
}

## Sets $set (SQL assignments) on the row when its rowVersion is still $row_version.
## 'ok', 'changed' when the row changed or went away since it was read, or 'error'.
function autoflow_stage_set( $link, $lims_db, $request_id, $row_version, $set )
{
   $sql = "UPDATE `{$lims_db}`.autoflowAnalysis SET {$set} WHERE requestID = " . (int) $request_id
        . " AND rowVersion = " . (int) $row_version;
   if ( ! autoflow_stage_query( $link, $sql ) )
      return 'error';
   return mysqli_affected_rows( $link ) === 1 ? 'ok' : 'changed';
}

## Sets the final $set on the row (none when '') and moves it to history, in one transaction: the row is locked
## and its version rechecked, the copy names its columns and must copy the one row, and the live
## row is deleted only after that. 'ok', 'changed' (nothing written) or 'error' (rolled back).
function autoflow_stage_finish( $link, $lims_db, $request_id, $row_version, $set )
{
   $id   = (int) $request_id;
   $live = "`{$lims_db}`.autoflowAnalysis";
   $hist = "`{$lims_db}`.autoflowAnalysisHistory";
   $cols = AUTOFLOW_HISTORY_COLUMNS;
   try
   {
      if ( ! mysqli_begin_transaction( $link ) )
      {
         $GLOBALS[ 'autoflow_stage_error' ] = 'could not begin a transaction: ' . mysqli_error( $link );
         return 'error';
      }
      $res = autoflow_stage_query( $link, "SELECT rowVersion FROM {$live} WHERE requestID = {$id} FOR UPDATE" );
      if ( ! $res )
         return autoflow_stage_rollback( $link, 'error' );
      $row = mysqli_fetch_row( $res );
      if ( ! $row || (int) $row[ 0 ] !== (int) $row_version )
         return autoflow_stage_rollback( $link, 'changed' );
      $steps = array();
      if ( $set !== '' )
         $steps[] = array( "UPDATE {$live} SET {$set} WHERE requestID = {$id}", 1 );
      array_push( $steps,
         array( "DELETE FROM {$hist} WHERE requestID = {$id}", null ),
         array( "INSERT INTO {$hist} ( {$cols} ) SELECT {$cols} FROM {$live} WHERE requestID = {$id}", 1 ),
         array( "DELETE FROM {$live} WHERE requestID = {$id}", 1 ) );
      foreach ( $steps as list( $sql, $rows ) )
      {
         if ( ! autoflow_stage_query( $link, $sql ) )
            return autoflow_stage_rollback( $link, 'error' );
         if ( $rows !== null && mysqli_affected_rows( $link ) !== $rows )
         {
            $GLOBALS[ 'autoflow_stage_error' ] = mysqli_affected_rows( $link ) . " rows, not $rows: $sql";
            return autoflow_stage_rollback( $link, 'error' );
         }
      }
      return mysqli_commit( $link ) ? 'ok' : autoflow_stage_rollback( $link, 'error' );
   }
   catch ( Throwable $e )
   {
      $GLOBALS[ 'autoflow_stage_error' ] = $e->getMessage();
      return autoflow_stage_rollback( $link, 'error' );
   }
}

function autoflow_stage_rollback( $link, $outcome )
{
   try
   {
      mysqli_rollback( $link );
   }
   catch ( Throwable $e )
   {
   }
   return $outcome;
}
