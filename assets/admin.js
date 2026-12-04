/* global CQC_YO, jQuery, wp */
( function ( $ ) {
	'use strict';

	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	function post( action, data ) {
		return $.post( CQC_YO.ajaxUrl, $.extend( { action: action, nonce: CQC_YO.nonce }, data || {} ) );
	}

	/* ---------------- Settings: test connection ---------------- */
	$( document ).on( 'click', '.cqc-yo-test', function ( e ) {
		e.preventDefault();
		var provider = $( this ).data( 'provider' );
		var $out = $( '.cqc-yo-test-result[data-provider="' + provider + '"]' );
		$out.removeClass( 'ok err' ).text( __( 'Testing…', 'cqc-optimizer-for-yoast-seo' ) );
		post( 'cqc_yo_test_connection', { provider: provider } )
			.done( function ( r ) {
				$out.addClass( 'ok' ).text( r.data.message );
			} )
			.fail( function ( r ) {
				var msg = r && r.responseJSON && r.responseJSON.data ? r.responseJSON.data.message : __( 'Test failed.', 'cqc-optimizer-for-yoast-seo' );
				$out.addClass( 'err' ).text( msg );
			} );
	} );

	/* ---------------- Dashboard: review toggle ---------------- */
	$( document ).on( 'click', '.cqc-yo-review', function () {
		var pid = $( this ).data( 'post' );
		$( '#cqc-yo-review-' + pid ).toggle();
	} );

	/* ---------------- Dashboard: apply / discard pending ---------------- */
	$( document ).on( 'click', '.cqc-yo-apply', function () {
		var $btn = $( this );
		var pid = $btn.data( 'post' );
		var $res = $btn.closest( '.cqc-yo-actions' ).find( '.cqc-yo-action-result' );
		$btn.prop( 'disabled', true );
		$res.text( __( 'Applying…', 'cqc-optimizer-for-yoast-seo' ) );
		post( 'cqc_yo_apply_pending', { post_id: pid } )
			.done( function ( r ) { $res.text( r.data.message ); } )
			.fail( function () { $res.text( __( 'Failed.', 'cqc-optimizer-for-yoast-seo' ) ); $btn.prop( 'disabled', false ); } );
	} );

	$( document ).on( 'click', '.cqc-yo-discard', function () {
		var $btn = $( this );
		var pid = $btn.data( 'post' );
		var $res = $btn.closest( '.cqc-yo-actions' ).find( '.cqc-yo-action-result' );
		if ( ! window.confirm( __( 'Discard the proposed changes for this post?', 'cqc-optimizer-for-yoast-seo' ) ) ) { return; }
		$res.text( __( 'Discarding…', 'cqc-optimizer-for-yoast-seo' ) );
		post( 'cqc_yo_discard_pending', { post_id: pid } )
			.done( function ( r ) { $res.text( r.data.message ); } )
			.fail( function () { $res.text( __( 'Failed.', 'cqc-optimizer-for-yoast-seo' ) ); } );
	} );

	/* ---------------- Bulk update ---------------- */
	var bulk = { ids: [], index: 0, running: false, force: false, applyMode: 'inherit' };

	function selectedApplyMode() {
		return $( 'input[name="cqc-yo-apply-mode"]:checked' ).val() || 'inherit';
	}

	function renderProgress() {
		var total = bulk.ids.length;
		var done = bulk.index;
		var pct = total ? Math.round( ( done / total ) * 100 ) : 0;
		$( '#cqc-yo-bar-fill' ).css( 'width', pct + '%' );
		/* translators: 1: items processed, 2: total items, 3: percent complete. */
		$( '#cqc-yo-progress-text' ).text( sprintf( __( '%1$d / %2$d processed (%3$d%%)', 'cqc-optimizer-for-yoast-seo' ), done, total, pct ) );
	}

	function logRow( r ) {
		var titleCell = r.edit ? '<a href="' + r.edit + '" target="_blank">' + r.title + '</a>' : r.title;
		var $tr = $( '<tr/>' );
		$tr.append( '<td>' + titleCell + '</td>' );
		$tr.append( '<td><span class="cqc-yo-badge cqc-yo-' + r.status + '">' + r.status + '</span></td>' );
		$tr.append( $( '<td/>' ).text( r.message ) );
		$( '#cqc-yo-log tbody' ).prepend( $tr );
	}

	function processNext() {
		if ( ! bulk.running || bulk.index >= bulk.ids.length ) {
			bulk.running = false;
			$( '#cqc-yo-start' ).prop( 'disabled', false ).show();
			$( '#cqc-yo-stop' ).hide();
			if ( bulk.index >= bulk.ids.length && bulk.ids.length ) {
				$( '#cqc-yo-progress-text' ).append( ' ' + __( '— done.', 'cqc-optimizer-for-yoast-seo' ) );
			}
			return;
		}
		var pid = bulk.ids[ bulk.index ];
		post( 'cqc_yo_process_one', { post_id: pid, force: bulk.force ? 1 : 0, apply_mode: bulk.applyMode } )
			.done( function ( r ) { logRow( r.data ); } )
			.fail( function () { logRow( { title: '#' + pid, status: 'error', message: __( 'Request failed.', 'cqc-optimizer-for-yoast-seo' ) } ); } )
			.always( function () {
				bulk.index++;
				renderProgress();
				setTimeout( processNext, 400 );
			} );
	}

	$( '#cqc-yo-start' ).on( 'click', function () {
		var $btn = $( this );
		bulk.force = $( '#cqc-yo-force' ).is( ':checked' );
		bulk.applyMode = selectedApplyMode();
		$btn.prop( 'disabled', true ).text( __( 'Finding candidates…', 'cqc-optimizer-for-yoast-seo' ) );
		post( 'cqc_yo_collect_candidates', { force: bulk.force ? 1 : 0 } )
			.done( function ( r ) {
				bulk.ids = r.data.ids || [];
				bulk.index = 0;
				$btn.text( __( 'Find candidates & start', 'cqc-optimizer-for-yoast-seo' ) );
				if ( ! bulk.ids.length ) {
					$btn.prop( 'disabled', false );
					$( '#cqc-yo-progress' ).show();
					$( '#cqc-yo-progress-text' ).text( __( 'No candidates found in the "ok" score range.', 'cqc-optimizer-for-yoast-seo' ) );
					return;
				}
				bulk.running = true;
				$( '#cqc-yo-progress, #cqc-yo-log' ).show();
				$btn.hide();
				$( '#cqc-yo-stop' ).show();
				renderProgress();
				processNext();
			} )
			.fail( function () {
				$btn.prop( 'disabled', false ).text( __( 'Find candidates & start', 'cqc-optimizer-for-yoast-seo' ) );
			} );
	} );

	$( '#cqc-yo-stop' ).on( 'click', function () {
		bulk.running = false;
		$( this ).hide();
		$( '#cqc-yo-start' ).prop( 'disabled', false ).show();
	} );

	/* ---------------- Bulk: preview a single post (dry run) ---------------- */
	$( '#cqc-yo-preview-btn' ).on( 'click', function ( e ) {
		e.preventDefault();
		var pid = $( '#cqc-yo-preview-id' ).val() || $( '#cqc-yo-preview-select' ).val();
		var $result = $( '#cqc-yo-preview-result' );
		var $spinner = $( '#cqc-yo-preview-spinner' );
		if ( ! pid ) {
			$result.html( '<div class="notice notice-warning inline"><p>' + $( '<span/>' ).text( __( 'Choose a post or enter a post ID first.', 'cqc-optimizer-for-yoast-seo' ) ).html() + '</p></div>' );
			return;
		}
		var $btn = $( this );
		$btn.prop( 'disabled', true );
		$spinner.addClass( 'is-active' );
		$result.html( $( '<p class="description"/>' ).text( __( 'Running preview — calling the LLM, this can take a few seconds…', 'cqc-optimizer-for-yoast-seo' ) ) );
		post( 'cqc_yo_preview_one', { post_id: pid } )
			.done( function ( r ) {
				$result.html( ( r.data && r.data.html ) ? r.data.html : $( '<p/>' ).text( r.data.message || __( 'Done.', 'cqc-optimizer-for-yoast-seo' ) ) );
			} )
			.fail( function ( r ) {
				var msg = r && r.responseJSON && r.responseJSON.data ? r.responseJSON.data.message : __( 'Preview failed.', 'cqc-optimizer-for-yoast-seo' );
				$result.html( $( '<div class="notice notice-error inline"><p></p></div>' ) );
				$result.find( 'p' ).text( msg );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
				$spinner.removeClass( 'is-active' );
			} );
	} );

	/* ---------------- Background run: optimize-all + apply/discard queue ------ */
	var poll = null;

	var RUN_LABELS = {
		optimize: __( 'Optimizing posts', 'cqc-optimizer-for-yoast-seo' ),
		apply_pending: __( 'Applying pending changes', 'cqc-optimizer-for-yoast-seo' ),
		discard_pending: __( 'Discarding pending changes', 'cqc-optimizer-for-yoast-seo' )
	};

	function renderRun( run ) {
		var $panel = $( '#cqc-yo-run-panel' );
		if ( ! run ) { $panel.hide(); return; }
		$panel.show();
		var c = run.counts || {};
		var pct = typeof run.percent === 'number' ? run.percent : 0;
		$( '#cqc-yo-run-title' ).text( RUN_LABELS[ run.type ] || __( 'Background run', 'cqc-optimizer-for-yoast-seo' ) );
		// Show the message only when it adds something (not just "Paused." after "paused").
		var msg = run.message || '';
		if ( msg.replace( /\.$/, '' ).toLowerCase() === String( run.state ).toLowerCase() ) { msg = ''; }
		$( '#cqc-yo-run-state' ).text( run.state + ( msg ? ' — ' + msg : '' ) );
		$( '#cqc-yo-run-fill' ).css( 'width', pct + '%' );
		/* translators: 1: items processed, 2: total items, 3: percent complete. */
		$( '#cqc-yo-run-text' ).text( sprintf( __( '%1$d / %2$d processed (%3$d%%)', 'cqc-optimizer-for-yoast-seo' ), c.processed || 0, c.total || 0, pct ) );
		$( '#cqc-yo-run-counts' ).text(
			sprintf(
				/* translators: 1: optimized count, 2: applied count, 3: no-change count, 4: skipped count, 5: error count. */
				__( 'optimized %1$d · applied %2$d · no change %3$d · skipped %4$d · errors %5$d', 'cqc-optimizer-for-yoast-seo' ),
				c.optimized || 0,
				c.applied || 0,
				c.nochange || 0,
				c.skipped || 0,
				c.error || 0
			)
		);
		var active = run.state === 'running' || run.state === 'paused';
		$( '.cqc-yo-run-ctl[data-control="pause"]' ).prop( 'disabled', run.state !== 'running' );
		$( '.cqc-yo-run-ctl[data-control="resume"]' ).prop( 'disabled', run.state !== 'paused' );
		$( '.cqc-yo-run-ctl[data-control="cancel"]' ).prop( 'disabled', ! active );
		return active;
	}

	function refreshStatus() {
		post( 'cqc_yo_run_status' )
			.done( function ( r ) {
				var data = r.data || {};
				if ( typeof data.pending === 'number' ) {
					$( '#cqc-yo-pending-count' ).text( data.pending );
					$( '#cqc-yo-pending-bar' ).toggle( data.pending > 0 );
				}
				var active = renderRun( data.run );
				if ( ! active && poll ) { window.clearInterval( poll ); poll = null; }
			} );
	}

	function startPolling() {
		refreshStatus();
		if ( poll ) { window.clearInterval( poll ); }
		poll = window.setInterval( refreshStatus, 3000 );
	}

	function startRun( type, force ) {
		var data = { type: type, force: force ? 1 : 0, apply_mode: selectedApplyMode() };
		return post( 'cqc_yo_run_start', data )
			.done( function ( r ) {
				renderRun( r.data && r.data.run );
				startPolling();
			} )
			.fail( function ( r ) {
				var msg = r && r.responseJSON && r.responseJSON.data ? r.responseJSON.data.message : __( 'Could not start the run.', 'cqc-optimizer-for-yoast-seo' );
				window.alert( msg );
			} );
	}

	$( '#cqc-yo-run-optimize' ).on( 'click', function ( e ) {
		e.preventDefault();
		startRun( 'optimize', $( '#cqc-yo-force' ).is( ':checked' ) );
	} );

	$( document ).on( 'click', '.cqc-yo-run-apply-all', function ( e ) {
		e.preventDefault();
		var type = $( this ).data( 'type' );
		var message = type === 'discard_pending'
			? __( 'This will discard ALL pending changes in the background. Continue?', 'cqc-optimizer-for-yoast-seo' )
			: __( 'This will apply ALL pending changes in the background. Changes flagged for AI-style phrases are skipped and stay pending while the guard is on. Continue?', 'cqc-optimizer-for-yoast-seo' );
		if ( ! window.confirm( message ) ) { return; }
		startRun( type, false );
	} );

	$( document ).on( 'click', '.cqc-yo-run-ctl', function ( e ) {
		e.preventDefault();
		var control = $( this ).data( 'control' );
		post( 'cqc_yo_run_control', { control: control } )
			.done( function ( r ) {
				renderRun( r.data && r.data.run );
				startPolling();
			} );
	} );

	// Resume polling on load if a run is already active (tab reopened).
	if ( $( '#cqc-yo-run-panel' ).length ) {
		refreshStatus();
	}

} )( jQuery );
