<?php
/**
 * Email layout. Override by copying to yourtheme/qbo-gcal-booking/emails/layout.php.
 *
 * @package QboGcalBooking
 * @var string $title
 * @var string $body  Pre-escaped HTML.
 */

defined( 'ABSPATH' ) || exit;
?>
<!doctype html>
<html><head><meta charset="utf-8"><title><?php echo esc_html( $title ); ?></title></head>
<body style="margin:0;background:#f4f5f7;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1f2937">
<div style="max-width:600px;margin:0 auto;padding:24px">
	<div style="background:#fff;border-radius:8px;padding:28px">
		<h2 style="margin-top:0;font-size:20px"><?php echo esc_html( $title ); ?></h2>
		<?php echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts. ?>
	</div>
	<p style="font-size:12px;color:#6b7280;text-align:center"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>
</div>
</body></html>
