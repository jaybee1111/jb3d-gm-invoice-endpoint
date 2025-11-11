<?php
/**
 * Plugin Name: JB3D – GM Invoice Endpoint (capture attachment, safe triggers, admin-only send, auto-rename)
 * Description: Ensures a German Market invoice PDF exists and returns its URL in the new pattern:
 *              Rechnung-<invoice_number>-Bestellung-<order_number>.pdf (no legacy fallback).
 *              Triggers Woo/GM email pipeline to build the PDF, captures the attachment and saves it
 *              into /uploads/rechnungs-pdfs/, without sending real emails (unless allow_send=1 -> admin only).
 * Author: JB3D
 */

if ( ! defined('ABSPATH') ) exit;

/** SECURITY: set a shared secret in wp-config.php, e.g.:
 *  define('JB3D_INVOICE_SECRET', 'put-a-long-random-secret-here');
 */
if ( ! defined('JB3D_INVOICE_SECRET') ) {
	add_action('init', function(){ error_log('[JB3D Invoice] JB3D_INVOICE_SECRET not defined'); });
	return;
}

/* ------------------------- Routes ------------------------- */

add_action('rest_api_init', function () {
	register_rest_route('jb3d/v1', '/invoice/generate', [
		'methods'             => 'POST',
		'callback'            => 'jb3d_invoice_generate_handler',
		'permission_callback' => 'jb3d_invoice_permission',
		'args' => [
			'order_id'   => [ 'type' => 'integer', 'required' => true ],
			'allow_send' => [ 'type' => 'integer', 'required' => false ],
		],
	]);
	register_rest_route('jb3d/v1', '/invoice/diag', [
		'methods'             => 'GET',
		'callback'            => 'jb3d_invoice_diag_handler',
		'permission_callback' => '__return_true',
	]);
	register_rest_route('jb3d/v1', '/invoice/diag2', [
		'methods'             => 'GET',
		'callback'            => 'jb3d_invoice_diag2_handler',
		'permission_callback' => '__return_true',
	]);
	register_rest_route('jb3d/v1', '/invoice/diag3', [
		'methods'             => 'GET',
		'callback'            => 'jb3d_invoice_diag3_handler',
		'permission_callback' => '__return_true',
	]);
});

function jb3d_invoice_permission( WP_REST_Request $req ) {
	$hdr = (string) $req->get_header('x-jb3d-secret');
	return hash_equals( (string) JB3D_INVOICE_SECRET, $hdr );
}

/* ------------------------- Capture state ------------------------- */

/** Holds capture context during a single request */
global $JB3D_CAPTURE_CTX;
$JB3D_CAPTURE_CTX = [
	'enabled'      => false,
	'order_id'     => 0,
	'order_number' => '',
	'target_dir'   => '',
	'target_url'   => '',
	'found_path'   => '',
	'saved_name'   => '',
];

/** Start capturing invoice attachments from Woo email pipeline */
function jb3d_begin_capture_email_attachments( $order_id, $order_number, $dir, $url ) {
	global $JB3D_CAPTURE_CTX;
	$JB3D_CAPTURE_CTX = [
		'enabled'      => true,
		'order_id'     => absint($order_id),
		'order_number' => (string)$order_number,
		'target_dir'   => trailingslashit($dir),
		'target_url'   => trailingslashit($url),
		'found_path'   => '',
		'saved_name'   => '',
	];

	if ( ! file_exists($JB3D_CAPTURE_CTX['target_dir']) ) {
		wp_mkdir_p($JB3D_CAPTURE_CTX['target_dir']);
	}

	add_filter('woocommerce_email_attachments', 'jb3d_capture_attachments_filter', 9999, 4);
}

/** Stop capturing and return saved URL (or empty) */
function jb3d_end_capture_email_attachments() {
	remove_filter('woocommerce_email_attachments', 'jb3d_capture_attachments_filter', 9999);
	global $JB3D_CAPTURE_CTX;
	if ( $JB3D_CAPTURE_CTX['enabled'] && $JB3D_CAPTURE_CTX['saved_name'] ) {
		$url = $JB3D_CAPTURE_CTX['target_url'] . $JB3D_CAPTURE_CTX['saved_name'];
		$JB3D_CAPTURE_CTX['enabled'] = false;
		return $url;
	}
	$JB3D_CAPTURE_CTX['enabled'] = false;
	return '';
}

/** Capture any PDF attachment produced during Woo email rendering and mirror it into our folder */
function jb3d_capture_attachments_filter( $attachments, $email_id, $order, $email_obj ) {
	global $JB3D_CAPTURE_CTX;
	if ( empty($JB3D_CAPTURE_CTX['enabled']) ) return $attachments;
	if ( ! is_array($attachments) || empty($attachments) ) return $attachments;

	$order_id     = $JB3D_CAPTURE_CTX['order_id'];
	$order_number = $JB3D_CAPTURE_CTX['order_number'];
	$dir          = $JB3D_CAPTURE_CTX['target_dir'];

	foreach ( $attachments as $path ) {
		if ( ! is_string($path) || ! file_exists($path) ) continue;
		if ( strtolower(substr($path, -4)) !== '.pdf' ) continue;

		$invoice_number = '';
		if ( $order instanceof WC_Order ) {
			$invoice_number = jb3d_get_invoice_number_from_meta( $order, true );
		}
		if ( ! $invoice_number ) {
			$base = basename($path);
			$maybe = jb3d_extract_inv_no_from_filename($base);
			if ( $maybe ) $invoice_number = $maybe;
		}
		if ( ! $invoice_number ) {
			$invoice_number = 'unknown-' . time();
		}

		$new_name = "Rechnung-{$invoice_number}-Bestellung-{$order_number}.pdf";
		$dest     = $dir . $new_name;

		if ( $JB3D_CAPTURE_CTX['saved_name'] ) continue;
		if ( @copy($path, $dest) ) {
			$JB3D_CAPTURE_CTX['found_path'] = $path;
			$JB3D_CAPTURE_CTX['saved_name'] = $new_name;
			break;
		}
	}

	return $attachments;
}

/* ------------------------- Main handler ------------------------- */

function jb3d_invoice_generate_handler( WP_REST_Request $req ) {
	if ( ! hash_equals( (string) JB3D_INVOICE_SECRET, (string) $req->get_header('x-jb3d-secret') ) ) {
		return new WP_REST_Response([ 'ok' => false, 'error' => 'unauthorized' ], 401);
	}

	$order_id   = absint( $req->get_param('order_id') );
	$allow_send = (int) $req->get_param('allow_send') === 1;

	if ( ! $order_id ) {
		return new WP_REST_Response([ 'ok' => false, 'error' => 'Missing order_id' ], 400);
	}

	$order = wc_get_order( $order_id );
	if ( ! $order ) {
		return new WP_REST_Response([ 'ok' => false, 'error' => "Order {$order_id} not found" ], 404);
	}

	$order_number   = method_exists($order, 'get_order_number') ? $order->get_order_number() : $order_id;
	$invoice_number = jb3d_get_invoice_number_from_meta( $order ); // may be empty

	$uploads = wp_upload_dir();
	$dir = trailingslashit( $uploads['basedir'] ) . 'rechnungs-pdfs/';
	$url = trailingslashit( $uploads['baseurl'] ) . 'rechnungs-pdfs/';
	if ( ! file_exists( $dir ) ) wp_mkdir_p( $dir );

	/* 1) Already saved new-name file? */
	if ( $invoice_number ) {
		$new_name = "Rechnung-{$invoice_number}-Bestellung-{$order_number}.pdf";
		if ( file_exists( $dir . $new_name ) ) {
			return new WP_REST_Response([
				'ok'=>true,'generated'=>false,
				'order_id'=>$order_id,'order_number'=>(string)$order_number,
				'invoice_number'=>(string)$invoice_number,
				'pdf_url'=>$url.$new_name,'variant'=>'new','used'=>['scan'=>['by_meta']],
			], 200);
		}
	}

	/* 2) Scan for any existing new-name pattern for this order number */
	$match = jb3d_find_existing_invoice_by_pattern( $dir, $order_number );
	if ( $match ) {
		return new WP_REST_Response([
			'ok'=>true,'generated'=>false,
			'order_id'=>$order_id,'order_number'=>(string)$order_number,
			'invoice_number'=>jb3d_extract_inv_no_from_filename( basename($match) ),
			'pdf_url'=>$url.basename($match),'variant'=>'new','used'=>['scan'=>['by_glob']],
		], 200);
	}

	/* 3) Build via safe triggers + capture attachments */

	// Try direct GM actions (often no-ops depending on version)
	do_action( 'woocommerce_german_market_generate_invoice_pdf', $order_id );
	do_action( 'wgm_generate_invoice_pdf', $order_id );
	do_action( 'wgm_create_invoice_pdf', $order_id );

	if ( class_exists('WGM_Invoice') && method_exists('WGM_Invoice', 'generate_pdf') ) {
		try { WGM_Invoice::generate_pdf( $order_id ); } catch (\Throwable $e) {}
	}

	jb3d_begin_capture_email_attachments( $order_id, $order_number, $dir, $url );
	$email_triggers = jb3d_try_email_attachment_generation( $order, $allow_send );
	$captured_url   = jb3d_end_capture_email_attachments();

	// Re-check meta and FS
	$invoice_number = jb3d_get_invoice_number_from_meta( $order, true );

	// If we captured a file, and now have the real invoice number, rename it to the correct target filename
	if ( $captured_url ) {
		$parsed  = parse_url( $captured_url, PHP_URL_PATH );
		$base    = $parsed ? basename( $parsed ) : '';

		if ( $base && file_exists( $dir . $base ) ) {
			if ( $invoice_number && str_starts_with( $base, 'Rechnung-unknown-' ) ) {
				$new_name = "Rechnung-{$invoice_number}-Bestellung-{$order_number}.pdf";
				$old      = $dir . $base;
				$new      = $dir . $new_name;
				if ( $base !== $new_name && ! file_exists( $new ) ) {
					@rename( $old, $new );
					$captured_url = $url . $new_name;
					$base         = $new_name;
				}
			}

			return new WP_REST_Response([
				'ok'=>true,'generated'=>true,
				'order_id'=>$order_id,'order_number'=>(string)$order_number,
				'invoice_number'=>$invoice_number ?: jb3d_extract_inv_no_from_filename( $base ),
				'pdf_url'=>$captured_url,'variant'=>'captured',
				'used'=>['email_triggers'=>$email_triggers,'scan'=>['captured_attachment']],
			], 200);
		}
	}

	// If we didn’t capture but meta is set and file exists under the proper name, return it
	if ( $invoice_number ) {
		$new_name = "Rechnung-{$invoice_number}-Bestellung-{$order_number}.pdf";
		if ( file_exists( $dir . $new_name ) ) {
			return new WP_REST_Response([
				'ok'=>true,'generated'=>true,
				'order_id'=>$order_id,'order_number'=>(string)$order_number,
				'invoice_number'=>(string)$invoice_number,
				'pdf_url'=>$url.$new_name,'variant'=>'new',
				'used'=>['email_triggers'=>$email_triggers,'scan'=>['post_meta']],
			], 200);
		}
	}

	// Not found
	return new WP_REST_Response([
		'ok'=>false,'generated'=>false,
		'order_id'=>$order_id,'order_number'=>(string)$order_number,
		'invoice_number'=>(string)$invoice_number,
		'message'=>'Invoice not found; generation attempts did not produce a saved file.',
		'diag'=>jb3d_invoice_diag( $dir ),
	], 202);
}

/* ------------------------- Helpers ------------------------- */

/** Enhanced meta fetch with broader keys + heuristic scan */
function jb3d_get_invoice_number_from_meta( $order, $reload = false ) {
	if ( $reload ) {
		$order = wc_get_order( is_object($order) ? $order->get_id() : absint($order) );
	}
	if ( ! $order instanceof WC_Order ) return '';

	// Known keys (extended)
	$keys = [
		'_wgm_invoice_number',
		'wgm_invoice_number',
		'_wgm_invoice_number_formatted',
		'_wgm_invoice_pdf_number',
		'_wgm_running_invoice_number',
		'_wcpdf_invoice_number',
		'_wcpdf_invoice_number_formatted',
		'invoice_number',
		'_invoice_number',
	];
	foreach ( $keys as $k ) {
		$v = $order->get_meta( $k, true );
		if ( ! empty( $v ) ) {
			return (string) $v;
		}
	}

	// Heuristic: scan any meta with "invoice"
	$metas = $order->get_meta_data();
	foreach ( $metas as $m ) {
		$data = method_exists($m,'get_data') ? $m->get_data() : [];
		$k = $m->key ?? ($data['key'] ?? '');
		if ( $k && stripos($k, 'invoice') !== false ) {
			$val = $m->value ?? ($data['value'] ?? '');
			if ( is_scalar($val) ) {
				$s = (string)$val;
				if ( preg_match('/([0-9]{3,})/', $s, $mm) ) {
					return $mm[1];
				}
			} elseif ( is_array($val) || is_object($val) ) {
				$flat = wp_json_encode( $val );
				if ( preg_match('/"number"\s*:\s*"?(?<num>[0-9]{3,})"?/i', $flat, $mm) ) {
					return $mm['num'];
				}
			}
		}
	}

	return '';
}

/** Scan uploads/rechnungs-pdfs for Rechnung-*-Bestellung-<order_number>.pdf */
function jb3d_find_existing_invoice_by_pattern( $dir, $order_number ) {
	if ( ! file_exists($dir) || ! is_dir($dir) ) return '';
	$pattern = trailingslashit($dir) . 'Rechnung-*' . '-Bestellung-' . $order_number . '.pdf';
	$matches = glob( $pattern );
	if ( is_array($matches) && ! empty($matches) ) {
		usort($matches, function($a,$b){ return filemtime($b) <=> filemtime($a); });
		return $matches[0];
	}
	return '';
}

/** Extract invoice number part from "Rechnung-<no>-Bestellung-<order>.pdf" */
function jb3d_extract_inv_no_from_filename( $fname ) {
	if ( preg_match('/^Rechnung-(.+)-Bestellung-\d+\.pdf$/', $fname, $m) ) {
		return $m[1];
	}
	return '';
}

/**
 * Trigger Woo emails so GM can build/save the PDF.
 * - If $allow_send === false: hard block any sending (no mail leaves).
 * - If $allow_send === true: allow sending, but force recipient to admin only.
 */
function jb3d_try_email_attachment_generation( $order, $allow_send = false ) {
	$called = [];

	if ( ! function_exists('WC') || ! method_exists( WC(), 'mailer' ) ) return $called;
	$mailer = WC()->mailer();
	if ( ! $mailer || ! method_exists( $mailer, 'get_emails' ) ) return $called;

	$emails = $mailer->get_emails();
	if ( ! is_array( $emails ) ) return $called;

	$ids = [ 'customer_invoice', 'customer_processing_order', 'customer_completed_order', 'customer_on_hold_order' ];
	$admin_to = get_option('admin_email') ?: 'noreply@example.com';

	// Force-enable & set recipient to admin for targets
	$enable_filters = [];
	$recipient_filters = [];
	foreach ( $ids as $id ) {
		$fn_enable = function( $enabled ) { return true; };
		add_filter( "woocommerce_email_enabled_{$id}", $fn_enable, 9999 );
		$enable_filters[] = [ "woocommerce_email_enabled_{$id}", $fn_enable ];

		$fn_recipient = function( $recipient, $order_obj ) use ( $admin_to ) { return $admin_to; };
		add_filter( "woocommerce_email_recipient_{$id}", $fn_recipient, 9999, 2 );
		$recipient_filters[] = [ "woocommerce_email_recipient_{$id}", $fn_recipient ];
	}

	// Block or allow sending
	$shortcircuit = null;
	if ( ! $allow_send ) {
		$shortcircuit = function( $pre, $atts ) {
			return new WP_Error('jb3d_blocked_mail', 'JB3D block: invoice generation phase');
		};
		add_filter( 'pre_wp_mail', $shortcircuit, 9999, 2 );
	}

	// Trigger
	foreach ( $emails as $obj ) {
		if ( ! is_object( $obj ) ) continue;
		$id  = property_exists( $obj, 'id' ) ? $obj->id : '';
		if ( ! $id || ! in_array( $id, $ids, true ) ) continue;

		if ( method_exists( $obj, 'trigger' ) ) {
			try { $obj->trigger( $order->get_id() ); $called[] = $id . '::trigger'; } catch ( \Throwable $e ) {}
		}
		// Encourage attachment build
		try { apply_filters( 'woocommerce_email_attachments', [], $id, $order, $obj ); } catch ( \Throwable $e ) {}
	}

	// Unhook block if used
	if ( $shortcircuit ) remove_filter( 'pre_wp_mail', $shortcircuit, 9999 );

	// Cleanup
	foreach ( $enable_filters as $pair ) remove_filter( $pair[0], $pair[1], 9999 );
	foreach ( $recipient_filters as $pair ) remove_filter( $pair[0], $pair[1], 9999 );

	return $called;
}

/* ------------------------- Diagnostics ------------------------- */

function jb3d_invoice_diag( $dir ) {
	$funcs = [
		'wp_wc_invoice_pdf_create_pdf',
		'wp_wc_invoice_pdf_generate_pdf',
		'wp_wc_invoice_pdf_save_pdf',
		'wp_wc_invoice_pdf_render_pdf',
		'wp_wc_invoice_pdf_print_invoice',
		'wp_wc_invoice_pdf_output_invoice',
		'wp_wc_invoice_pdf_download_invoice',
	];
	$fn_exists = [];
	foreach ($funcs as $f) { $fn_exists[$f] = function_exists($f); }

	return [
		'gm_present'      => class_exists('WooCommerce_German_Market'),
		'wgm_invoice_cls' => class_exists('WGM_Invoice'),
		'gm_hooks'        => [
			'woocommerce_german_market_generate_invoice_pdf' => (bool) has_action('woocommerce_german_market_generate_invoice_pdf'),
			'wgm_generate_invoice_pdf'                       => (bool) has_action('wgm_generate_invoice_pdf'),
			'wgm_create_invoice_pdf'                         => (bool) has_action('wgm_create_invoice_pdf'),
		],
		'wcpdf_present'   => function_exists('wcpdf_get_document'),
		'dir_exists'      => file_exists($dir),
		'gm_proc_funcs'   => $fn_exists,
	];
}

function jb3d_invoice_diag_handler( WP_REST_Request $req ) {
	if ( ! hash_equals( (string) JB3D_INVOICE_SECRET, (string) $req->get_header('x-jb3d-secret') ) ) {
		return new WP_REST_Response([ 'ok' => false, 'error' => 'unauthorized' ], 401);
	}
	return new WP_REST_Response( jb3d_invoice_diag( trailingslashit( wp_upload_dir()['basedir'] ) . 'rechnungs-pdfs/' ), 200 );
}

function jb3d_invoice_diag2_handler( WP_REST_Request $req ) {
	if ( ! hash_equals( (string) JB3D_INVOICE_SECRET, (string) $req->get_header('x-jb3d-secret') ) ) {
		return new WP_REST_Response([ 'ok' => false, 'error' => 'unauthorized' ], 401);
	}
	$report = [ 'ok' => true, 'classes' => [], 'methods' => [] ];
	$targets = [ 'Woocommerce_Invoice_Pdf', 'Woocommerce_Running_Invoice_Number' ];
	foreach ($targets as $cls) {
		$report['classes'][$cls] = class_exists($cls);
		if (class_exists($cls)) $report['methods'][$cls] = get_class_methods($cls);
	}
	return new WP_REST_Response($report, 200);
}

function jb3d_invoice_diag3_handler( WP_REST_Request $req ) {
	if ( ! hash_equals( (string) JB3D_INVOICE_SECRET, (string) $req->get_header('x-jb3d-secret') ) ) {
		return new WP_REST_Response([ 'ok' => false, 'error' => 'unauthorized' ], 401);
	}
	$funcs = get_defined_functions();
	$user  = isset($funcs['user']) ? $funcs['user'] : [];
	$out   = [];
	foreach ($user as $fn) {
		$low = strtolower($fn);
		if (strpos($low,'invoice') !== false || strpos($low,'rechnung') !== false || strpos($low,'pdf') !== false) {
			$out[] = $fn;
		}
	}
	return new WP_REST_Response([ 'ok' => true, 'functions' => $out ], 200);
}
