<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', function () {
	add_management_page( 'Theme Data Uploader', 'Theme Data Uploader', 'manage_options', 'wptheme-data-uploader', 'wptdu_render_page' );
} );

function wptdu_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) return;
	$log = null;
	if ( isset( $_POST['wptdu_submit'] ) ) {
		check_admin_referer( 'wptdu_import' );
		$file = $_FILES['wptdu_zip'] ?? null;
		if ( ! $file || $file['error'] !== UPLOAD_ERR_OK || ! is_uploaded_file( $file['tmp_name'] ) ) {
			$log = array( array( 'error', 'Upload failed. Choose a .zip file and check your server upload size limit.' ) );
		} else {
			if ( function_exists( 'set_time_limit' ) ) @set_time_limit( 300 );
			$importer = new WPTDU_Importer( ! empty( $_POST['wptdu_overwrite'] ) );
			$log = $importer->run_zip( $file['tmp_name'] );
		}
	}
	$colors = array( 'ok' => '#008a20', 'skip' => '#646970', 'warn' => '#996800', 'error' => '#d63638' );
	?>
	<div class="wrap">
		<h1>Theme Data Uploader</h1>
		<?php if ( ! function_exists( 'update_field' ) ) : ?>
			<div class="notice notice-error"><p>ACF Pro is not active. Activate it before importing.</p></div>
		<?php endif; ?>
		<div class="card" style="max-width:760px">
			<h2>Upload data zip</h2>
			<form method="post" enctype="multipart/form-data">
				<?php wp_nonce_field( 'wptdu_import' ); ?>
				<p><input type="file" name="wptdu_zip" accept=".zip" required></p>
				<p><label><input type="checkbox" name="wptdu_overwrite" value="1"> Overwrite content that already exists</label><br>
				<span class="description">Off: existing pages, options and menus are left untouched and only missing items are added.<br>On: they are replaced with the values from the zip.</span></p>
				<p><button class="button button-primary" name="wptdu_submit" value="1">Import data</button></p>
			</form>
		</div>
		<?php if ( $log !== null ) : ?>
			<div class="card" style="max-width:760px">
				<h2>Import log</h2>
				<ul style="font-family:monospace">
				<?php foreach ( $log as $line ) : ?>
					<li style="color:<?php echo esc_attr( $colors[ $line[0] ] ); ?>">[<?php echo esc_html( strtoupper( $line[0] ) ); ?>] <?php echo esc_html( $line[1] ); ?></li>
				<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
	</div>
	<?php
}
