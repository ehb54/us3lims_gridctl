<?php
## The HPC result import (ultrascan-tickets#1357): one job's result files read first, then written
## as one unit of work, so a failure part-way leaves nothing behind and a retry starts clean.
require_once ( isset( $class_dir ) ? $class_dir : $GLOBALS[ 'class_dir' ] ) . 'us3_unit_of_work.php';

const JOB_RESULTS_NIL_GUID = '00000000-0000-0000-0000-000000000000';

## Reads the files analysis_files.txt lists, from the current directory, into import entries in
## file order. array( 'entries' => ..., 'error' => null ) or, for an unusable file,
## array( 'entries' => array(), 'error' => status message, 'log' => ..., 'mail' => ... ).
function job_results_entries( array $files )
{
   $entries = array();
   $meniscus = $mc_iteration = $variance = null;
   foreach ( $files as $file )
   {
      $split = explode( ';', $file );
      if ( count( $split ) > 1 )
      {
         list( $fn, $meniscus, $mc_iteration, $variance ) = $split;
         list( , $mc_iteration ) = explode( '=', $mc_iteration );
         list( , $variance     ) = explode( '=', $variance );
         list( , $meniscus     ) = explode( '=', $meniscus );
      }
      else
         $fn = $file;

      if ( preg_match( '/mdl.tmp$/', $fn ) )
         continue;

      if ( @filesize( $fn ) < 100 )
         return array( 'entries' => array(), 'error' => "Internal error - $fn is invalid",
                       'log' => "fn is invalid $fn", 'mail' => "Internal error\n$fn is invalid" );

      if ( preg_match( '/^job_statistics\.xml$/', $fn ) )
      {
         $xml = file_get_contents( $fn );
         $entries[] = array( 'kind' => 'job_stats', 'fn' => $fn, 'xml' => $xml,
                             'statistics' => parse_xml( $xml, 'statistics' ), 'id' => parse_xml( $xml, 'id' ) );
      }
      else if ( preg_match( '/\.noise/', $fn ) )
      {
         $xml = file_get_contents( $fn );
         $d   = parse_xml( $xml, 'noise' );
         $entries[] = array( 'kind' => 'noise', 'fn' => $fn, 'xml' => $xml, 'guid' => (string) $d[ 'noiseGUID' ],
                             'modelGUID' => (string) $d[ 'modelGUID' ], 'description' => (string) $d[ 'description' ],
                             'type' => $d[ 'type' ] == 'ri' ? 'ri_noise' : 'ti_noise' );
      }
      else if ( preg_match( '/\.mrecs/', $fn ) )
      {
         $xml  = file_get_contents( $fn );
         $d    = parse_xml( $xml, 'modelrecords' );
         $edit = (string) $d[ 'editGUID' ];
         $entries[] = array( 'kind' => 'mrecs', 'fn' => $fn, 'xml' => $xml, 'guid' => (string) $d[ 'mrecGUID' ],
                             'modelGUID' => (string) $d[ 'modelGUID' ], 'description' => (string) $d[ 'description' ],
                             'editGUID' => strlen( $edit ) < 36 ? '12345678-0123-5678-0123-567890123456' : $edit );
      }
      else if ( preg_match( '/\.model/', $fn ) )
      {
         $xml         = file_get_contents( $fn );
         $d           = parse_xml( $xml, 'model' );
         $description = (string) $d[ 'description' ];
         if ( $mc_iteration > 1 )
            $description = preg_replace( '/_mc[0-9]+/', sprintf( '_mcN%03d', $mc_iteration ), $description );
         $entries[] = array( 'kind' => 'model', 'fn' => $fn, 'xml' => $xml, 'guid' => (string) $d[ 'modelGUID' ],
                             'editGUID' => (string) $d[ 'editGUID' ], 'description' => $description,
                             'mc_iteration' => (string) $mc_iteration, 'meniscus' => (string) $meniscus,
                             'variance' => (string) $variance );
      }
      else
         $entries[] = array( 'kind' => 'other', 'fn' => $fn );
   }
   return array( 'entries' => $entries, 'error' => null );
}

## Writes one job's entries as one unit of work on $link, whose default database is the
## instance's. $ctx: us3_db, request_id (HPCAnalysisRequestID), result_id (HPCAnalysisResultID),
## person_id, edit_filename, autoflow_analysis_id, autoflow (get_autoflow_type_id()'s object or
## null) and client. It locks the HPC request, then for an autoflow stage the run lock and the
## run's models link, inserts the models, then their noise and model records, then the result
## data in file order, and appends the models to the link. Returns us3_unit_of_work::run()'s
## result; a retry of a committed import is 'replayed' and writes nothing.
function job_results_import( $link, array $entries, array $ctx )
{
   $parts = array();
   foreach ( $entries as $e )
      $parts[] = $e[ 'kind' ] . ':' . ( $e[ 'guid' ] ?? $e[ 'fn' ] );
   $op = array(
      'operationID'    => us3_unit_of_work::derived_operation_id( 'hpc.import',
                             array( (string) $ctx[ 'us3_db' ], (string) (int) $ctx[ 'result_id' ] ) ),
      'kind'           => 'hpc.import',
      'request'        => 'hpc.import:' . $ctx[ 'us3_db' ] . ':' . (int) $ctx[ 'result_id' ] . ':'
                          . hash( 'sha256', implode( "\n", $parts ) ),
      'actingPersonID' => 0,
      'client'         => (string) $ctx[ 'client' ] );

   return us3_unit_of_work::run( $link, $op, function ( us3_unit_of_work $uow ) use ( $link, $entries, $ctx ) {
      $uow->lock_root( 'HPCAnalysisRequest', (int) $ctx[ 'request_id' ] );

      $autoflow = $ctx[ 'autoflow' ];
      $models_link = null;
      if ( (int) $ctx[ 'autoflow_analysis_id' ] > 0 && $autoflow )
      {
         $uow->lock_root( 'gmpRun', (int) $autoflow->autoflowID );
         $models_link = $uow->rows( 'SELECT modelsDesc FROM autoflowModelsLink WHERE autoflowAnalysisID = ? FOR UPDATE',
                                    'i', array( (int) $ctx[ 'autoflow_analysis_id' ] ) );
      }

      $ids = array();
      $linked = array();
      foreach ( $entries as $i => $e )
      {
         if ( $e[ 'kind' ] !== 'model' )
            continue;
         ## A superglobal model has the nil editGUID: it is linked to the request's primary edited file.
         if ( $e[ 'editGUID' ] === JOB_RESULTS_NIL_GUID )
         {
            $edited = '(SELECT editedDataID FROM editedData WHERE filename = ? ORDER BY editedDataID LIMIT 1)';
            $edited_arg = (string) $ctx[ 'edit_filename' ];
         }
         else
         {
            $edited = '(SELECT editedDataID FROM editedData WHERE editGUID = ?)';
            $edited_arg = $e[ 'editGUID' ];
         }
         $uow->exec( "INSERT INTO model SET modelGUID = ?, editedDataID = $edited, description = ?, MCIteration = ?,"
                   . " meniscus = ?, variance = ?, xml = ?", 'sssssss',
                     array( $e[ 'guid' ], $edited_arg, $e[ 'description' ], $e[ 'mc_iteration' ], $e[ 'meniscus' ],
                            $e[ 'variance' ], $e[ 'xml' ] ) );
         $ids[ $i ] = (int) mysqli_insert_id( $link );
         ## Without a person for the investigator there is no owner row, as before.
         if ( (int) $ctx[ 'person_id' ] > 0 )
            $uow->exec( 'INSERT INTO modelPerson SET modelID = ?, personID = ?', 'ii',
                        array( $ids[ $i ], (int) $ctx[ 'person_id' ] ) );
         if ( $models_link !== null )
         {
            $edited_rows = $uow->rows( 'SELECT editedDataID FROM editedData WHERE editGUID = ?', 's', array( $e[ 'editGUID' ] ) );
            if ( count( $edited_rows ) === 1 )
               $linked[] = array( 'modelID' => (string) $ids[ $i ], 'modelGUID' => $e[ 'guid' ],
                                  'editeddataID' => (string) $edited_rows[ 0 ][ 'editedDataID' ] );
         }
      }

      ## Noise and model records name their model by GUID; it was inserted above.
      foreach ( $entries as $i => $e )
      {
         if ( $e[ 'kind' ] === 'noise' )
            $uow->exec( 'INSERT INTO noise SET noiseGUID = ?, modelGUID = ?,'
                      . ' editedDataID = (SELECT editedDataID FROM model WHERE modelGUID = ?),'
                      . ' modelID = (SELECT modelID FROM model WHERE modelGUID = ?),'
                      . ' noiseType = ?, description = ?, xml = ?', 'sssssss',
                        array( $e[ 'guid' ], $e[ 'modelGUID' ], $e[ 'modelGUID' ], $e[ 'modelGUID' ], $e[ 'type' ],
                               $e[ 'description' ], $e[ 'xml' ] ) );
         else if ( $e[ 'kind' ] === 'mrecs' )
            $uow->exec( 'INSERT INTO pcsa_modelrecs SET'
                      . ' editedDataID = (SELECT editedDataID FROM editedData WHERE editGUID = ?),'
                      . ' modelID = (SELECT modelID FROM model WHERE modelGUID = ?),'
                      . ' mrecsGUID = ?, description = ?, xml = ?', 'sssss',
                        array( $e[ 'editGUID' ], $e[ 'modelGUID' ], $e[ 'guid' ], $e[ 'description' ], $e[ 'xml' ] ) );
         else
            continue;
         $ids[ $i ] = (int) mysqli_insert_id( $link );
      }

      ## One result row per file, in file order. Statistics and unrecognized files carry the
      ## previous file's ID, and an unrecognized file its type too, as they always have.
      $type = '';
      $id   = 0;
      foreach ( $entries as $i => $e )
      {
         if ( isset( $ids[ $i ] ) )
         {
            $type = $e[ 'kind' ];
            $id   = $ids[ $i ];
         }
         else if ( $e[ 'kind' ] === 'job_stats' )
            $type = 'job_stats';
         $uow->exec( 'INSERT INTO HPCAnalysisResultData SET HPCAnalysisResultID = ?, HPCAnalysisResultType = ?, resultID = ?',
                     'isi', array( (int) $ctx[ 'result_id' ], $type, $id ) );
      }

      if ( $models_link !== null && $linked )
      {
         $desc = $models_link ? json_decode( (string) $models_link[ 0 ][ 'modelsDesc' ] ) : null;
         if ( ! is_object( $desc ) )
            $desc = new stdClass();
         $stage = (string) $autoflow->type;
         if ( ! isset( $desc->{ $stage } ) || ! is_array( $desc->{ $stage } ) )
            $desc->{ $stage } = array();
         foreach ( $linked as $l )
            $desc->{ $stage }[] = $l;
         if ( $models_link )
            $uow->exec( 'UPDATE autoflowModelsLink SET modelsDesc = ? WHERE autoflowAnalysisID = ?', 'si',
                        array( json_encode( $desc ), (int) $ctx[ 'autoflow_analysis_id' ] ) );
         else
            $uow->exec( 'INSERT INTO autoflowModelsLink SET autoflowAnalysisID = ?, modelsDesc = ?, autoflowID = ?', 'isi',
                        array( (int) $ctx[ 'autoflow_analysis_id' ], json_encode( $desc ), (int) $autoflow->autoflowID ) );
      }

      $count = array_count_values( array_column( $entries, 'kind' ) );
      return array( 'receipt' => array( 'models' => $count[ 'model' ] ?? 0, 'noise' => $count[ 'noise' ] ?? 0,
                                        'mrecs' => $count[ 'mrecs' ] ?? 0, 'resultData' => count( $entries ) ) );
   } );
}
