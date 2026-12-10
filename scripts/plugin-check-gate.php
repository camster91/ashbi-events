<?php
/**
 * Fail CI when Plugin Check reports anything: errors and warnings alike.
 *
 * Usage: php scripts/plugin-check-gate.php <results file>
 *
 * Reads the results file written by WordPress/plugin-check-action
 * (`wp plugin check --format=json`): a "FILE: <path>" line followed by a JSON
 * array of findings for that file. Any finding, an unreadable file or JSON
 * that does not parse exits 1, so a broken check can never pass.
 */

$file = $argv[1] ?? '';
if ( '' === $file || ! is_readable( $file ) ) {
    fwrite( STDERR, "Plugin Check results file not found: {$file}\n" );
    exit( 1 );
}

$lines    = preg_split( '/\R/', (string) file_get_contents( $file ) );
$findings = array();
$broken   = array();

for ( $i = 0, $count = count( $lines ); $i < $count; $i++ ) {
    if ( 0 !== strpos( $lines[ $i ], 'FILE: ' ) ) {
        continue;
    }
    $path    = substr( $lines[ $i ], 6 );
    $results = json_decode( $lines[ $i + 1 ] ?? '', true );
    $i++;
    if ( ! is_array( $results ) ) {
        $broken[] = $path;
        continue;
    }
    foreach ( $results as $result ) {
        $findings[] = sprintf(
            '%s %s:%d %s: %s',
            $result['type'] ?? 'UNKNOWN',
            $path,
            (int) ( $result['line'] ?? 0 ),
            $result['code'] ?? '',
            html_entity_decode( strip_tags( (string) ( $result['message'] ?? '' ) ), ENT_QUOTES )
        );
    }
}

foreach ( $broken as $path ) {
    fwrite( STDERR, "Could not read Plugin Check results for {$path}.\n" );
}
foreach ( $findings as $finding ) {
    fwrite( STDERR, $finding . "\n" );
}
if ( $broken || $findings ) {
    fwrite( STDERR, sprintf( "Plugin Check: %d finding(s). Warnings fail this job too; fix them before release.\n", count( $findings ) ) );
    exit( 1 );
}
echo "Plugin Check: no errors or warnings.\n";
