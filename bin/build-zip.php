<?php
/**
 * Build an installable ZIP: php bin/build-zip.php
 * Excludes tests, build tooling and dist output.
 *
 * @package QboGcalBooking
 */

$root    = dirname( __DIR__ );
$slug    = 'qbo-gcal-booking';
$version = preg_match( "/Version:\s*([\d.]+)/", file_get_contents( "$root/$slug.php" ), $m ) ? $m[1] : '0.0.0';
$out_dir = "$root/dist";
$zip     = "$out_dir/$slug-$version.zip";
$exclude = array( 'tests', 'bin', 'dist', '.git', '.github', 'node_modules', '.DS_Store' );

if ( ! is_dir( $out_dir ) ) {
	mkdir( $out_dir, 0755, true );
}
if ( file_exists( $zip ) ) {
	unlink( $zip );
}
$archive = new ZipArchive();
if ( true !== $archive->open( $zip, ZipArchive::CREATE ) ) {
	fwrite( STDERR, "Cannot create $zip\n" );
	exit( 1 );
}
$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
$count = 0;
foreach ( $it as $file ) {
	$rel = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
	if ( in_array( explode( '/', $rel )[0], $exclude, true ) ) {
		continue;
	}
	$archive->addFile( $file->getPathname(), "$slug/$rel" );
	++$count;
}
$archive->close();
echo "Built $zip ($count files)\n";
