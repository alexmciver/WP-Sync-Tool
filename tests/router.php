<?php
/**
 * Router for PHP's built-in server, doing what a subfolder network's .htaccess does:
 * /two/wp-admin/… and /two/wp-content/… are served from the main folder.
 */
$path = rawurldecode( (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
$root = $_SERVER['DOCUMENT_ROOT'];
if ( preg_match( '#^/[_0-9a-zA-Z-]+(/(?:wp-(?:content|admin|includes)/.*|[^/]+\.php))$#', $path, $m ) && ! file_exists( $root . $path ) ) {
	$file = $root . $m[1];
	$file = is_dir( $file ) ? rtrim( $file, '/' ) . '/index.php' : $file;
	if ( is_file( $file ) ) {
		if ( '.php' === substr( $file, -4 ) ) {
			$_SERVER['SCRIPT_FILENAME'] = $file;
			$_SERVER['SCRIPT_NAME']     = $path;
			$_SERVER['PHP_SELF']        = $path;
			chdir( dirname( $file ) );
			require $file;
			return true;
		}
		header( 'Content-Type: ' . ( mime_content_type( $file ) ?: 'application/octet-stream' ) );
		readfile( $file );
		return true;
	}
}
return false;
