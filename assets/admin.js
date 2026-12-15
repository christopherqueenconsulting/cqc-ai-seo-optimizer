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
		$out.removeClass( 'ok err' ).text( __( 'Testing…', 'cqc-ai-seo-optimizer' ) );
		post( 'cqc_yo_test_connection', { provider: provider } )
			.done( function ( r ) {
				$out.addClass( 'ok' ).text( r.data.message );
			} )
			.fail( function ( r ) {
				var msg = r && r.responseJSON && r.responseJSON.data ? r.responseJSON.data.message : __( 'Test failed.', 'cqc-ai-seo-optimizer' );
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
		$res.text( __( 'Applying…', 'cqc-ai-seo-optimizer' ) );
		post( 'cqc_yo_apply_pending', { post_id: pid } )
			.done( function ( r ) {
				$res.text( r && r.data && r.data.message ? r.data.message : __( 'Failed.', 'cqc-ai-seo-optimizer' ) );
				// A refused apply (success=false or data.ok=false) leaves the button usable.
				if ( ! r || ! r.success || ! r.data || ! r.data.ok ) { $btn.prop( 'disabled', false ); }
			} )
			.fail( function () { $res.text( __( 'Failed.', 'cqc-ai-seo-optimizer' ) ); $btn.prop( 'disabled', false ); } );
	} );

	$( document ).on( 'click', '.cqc-yo-discard', function () {
		var $btn = $( this );
		var pid = $btn.data( 'post' );
		var $res = $btn.closest( '.cqc-yo-actions' ).find( '.cqc-yo-action-result' );
		if ( ! window.confirm( __( 'Discard the proposed changes for this post?', 'cqc-ai-seo-optimizer' ) ) ) { return; }
		$res.text( __( 'Discarding…', 'cqc-ai-seo-optimizer' ) );
		post( 'cqc_yo_discard_pending', { post_id: pid } )
			.done( function ( r ) { $res.text( r.data.message ); } )
			.fail( function () { $res.text( __( 'Failed.', 'cqc-ai-seo-optimizer' ) ); } );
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
		$( '#cqc-yo-progress-text' ).text( sprintf( __( '%1$d / %2$d processed (%3$d%%)', 'cqc-ai-seo-optimizer' ), done, total, pct ) );
	}

	function logRow( r ) {
		var $title = $( '<td/>' );
		if ( r.edit ) {
			$title.append( $( '<a/>' ).attr( { href: r.edit, target: '_blank', rel: 'noopener noreferrer' } ).text( r.title ) );
		} else {
			$title.text( r.title );
		}
		var $status = $( '<td/>' ).append(
			$( '<span/>' ).addClass( 'cqc-yo-badge cqc-yo-' + r.status ).text( r.status )
		);
		var $tr = $( '<tr/>' );
		$tr.append( $title, $status, $( '<td/>' ).text( r.message ) );
		$( '#cqc-yo-log tbody' ).prepend( $tr );
	}

	function processNext() {
		if ( ! bulk.running || bulk.index >= bulk.ids.length ) {
			bulk.running = false;
			$( '#cqc-yo-start' ).prop( 'disabled', false ).show();
			$( '#cqc-yo-stop' ).hide();
			if ( bulk.index >= bulk.ids.length && bulk.ids.length ) {
				$( '#cqc-yo-progress-text' ).append( document.createTextNode( ' ' + __( '— done.', 'cqc-ai-seo-optimizer' ) ) );
			}
			return;
		}
		var pid = bulk.ids[ bulk.index ];
		post( 'cqc_yo_process_one', { post_id: pid, force: bulk.force ? 1 : 0, apply_mode: bulk.applyMode } )
			.done( function ( r ) { logRow( r.data ); } )
			.fail( function () { logRow( { title: '#' + pid, status: 'error', message: __( 'Request failed.', 'cqc-ai-seo-optimizer' ) } ); } )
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
		$btn.prop( 'disabled', true ).text( __( 'Finding candidates…', 'cqc-ai-seo-optimizer' ) );
		post( 'cqc_yo_collect_candidates', { force: bulk.force ? 1 : 0 } )
			.done( function ( r ) {
				bulk.ids = r.data.ids || [];
				bulk.index = 0;
				$btn.text( __( 'Find candidates & start', 'cqc-ai-seo-optimizer' ) );
				if ( ! bulk.ids.length ) {
					$btn.prop( 'disabled', false );
					$( '#cqc-yo-progress' ).show();
					$( '#cqc-yo-progress-text' ).text( __( 'No candidates found in the "ok" score range.', 'cqc-ai-seo-optimizer' ) );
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
				$btn.prop( 'disabled', false ).text( __( 'Find candidates & start', 'cqc-ai-seo-optimizer' ) );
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
			$result.empty().append( $( '<div class="notice notice-warning inline"><p></p></div>' ) );
			$result.find( 'p' ).text( __( 'Choose a post or enter a post ID first.', 'cqc-ai-seo-optimizer' ) );
			return;
		}
		var $btn = $( this );
		$btn.prop( 'disabled', true );
		$spinner.addClass( 'is-active' );
		$result.html( $( '<p class="description"/>' ).text( __( 'Running preview — calling the LLM, this can take a few seconds…', 'cqc-ai-seo-optimizer' ) ) );
		post( 'cqc_yo_preview_one', { post_id: pid } )
			.done( function ( r ) {
				$result.html( ( r.data && r.data.html ) ? r.data.html : $( '<p/>' ).text( r.data.message || __( 'Done.', 'cqc-ai-seo-optimizer' ) ) );
			} )
			.fail( function ( r ) {
				var msg = r && r.responseJSON && r.responseJSON.data ? r.responseJSON.data.message : __( 'Preview failed.', 'cqc-ai-seo-optimizer' );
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
		optimize: __( 'Optimizing posts', 'cqc-ai-seo-optimizer' ),
		apply_pending: __( 'Applying pending changes', 'cqc-ai-seo-optimizer' ),
		discard_pending: __( 'Discarding pending changes', 'cqc-ai-seo-optimizer' )
	};

	function renderRun( run ) {
		var $panel = $( '#cqc-yo-run-panel' );
		if ( ! run ) { $panel.hide(); return; }
		$panel.show();
		var c = run.counts || {};
		var pct = typeof run.percent === 'number' ? run.percent : 0;
		$( '#cqc-yo-run-title' ).text( RUN_LABELS[ run.type ] || __( 'Background run', 'cqc-ai-seo-optimizer' ) );
		// Show the message only when it adds something (not just "Paused." after "paused").
		var msg = run.message || '';
		if ( msg.replace( /\.$/, '' ).toLowerCase() === String( run.state ).toLowerCase() ) { msg = ''; }
		$( '#cqc-yo-run-state' ).text( run.state + ( msg ? ' — ' + msg : '' ) );
		$( '#cqc-yo-run-fill' ).css( 'width', pct + '%' );
		/* translators: 1: items processed, 2: total items, 3: percent complete. */
		$( '#cqc-yo-run-text' ).text( sprintf( __( '%1$d / %2$d processed (%3$d%%)', 'cqc-ai-seo-optimizer' ), c.processed || 0, c.total || 0, pct ) );
		$( '#cqc-yo-run-counts' ).text(
			sprintf(
				/* translators: 1: optimized count, 2: applied count, 3: no-change count, 4: skipped count, 5: error count. */
				__( 'optimized %1$d · applied %2$d · no change %3$d · skipped %4$d · errors %5$d', 'cqc-ai-seo-optimizer' ),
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
				var msg = r && r.responseJSON && r.responseJSON.data ? r.responseJSON.data.message : __( 'Could not start the run.', 'cqc-ai-seo-optimizer' );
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
			? __( 'This will discard ALL pending changes in the background. Continue?', 'cqc-ai-seo-optimizer' )
			: __( 'This will apply ALL pending changes in the background. Changes flagged for AI-style phrases are skipped and stay pending while the guard is on. Continue?', 'cqc-ai-seo-optimizer' );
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
