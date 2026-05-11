( function ( $ ) {
	'use strict';

	function renderMediaField() {
		var $button = $( '.cvt-media-button' );
		var $clear = $( '.cvt-media-clear' );
		var $input = $( '.cvt-media-input' );
		var $preview = $( '.cvt-media-preview' );
		var frame;

		function renderPreview( url ) {
			if ( ! url ) {
				url = contentViewsTrackerAdmin.defaultIconUrl;
			}

			if ( url ) {
				$preview.html( '<img src="' + url + '" alt="" />' );
				return;
			}

			$preview.html( '<span class="cvt-media-empty">' + contentViewsTrackerAdmin.placeholder + '</span>' );
		}

		$button.on( 'click', function ( event ) {
			event.preventDefault();

			if ( frame ) {
				frame.open();
				return;
			}

			frame = wp.media( {
				title: contentViewsTrackerAdmin.title,
				button: {
					text: contentViewsTrackerAdmin.button
				},
				multiple: false
			} );

			frame.on( 'select', function () {
				var attachment = frame.state().get( 'selection' ).first().toJSON();
				$input.val( attachment.url ).trigger( 'input' );
				renderPreview( attachment.url );
			} );

			frame.open();
		} );

		$clear.on( 'click', function ( event ) {
			event.preventDefault();
			$input.val( '' ).trigger( 'input' );
			renderPreview( '' );
		} );

		renderPreview( $input.val() );
	}

	function renderChart() {
		var shell = document.querySelector( '.cvt-chart-shell' );

		if ( ! shell ) {
			return;
		}

		var canvas = shell.querySelector( 'canvas' );
		var emptyState = shell.querySelector( '.cvt-chart-empty' );
		var chartData = shell.dataset.chart ? JSON.parse( shell.dataset.chart ) : null;

		if ( ! chartData || ! chartData.datasets || ! chartData.datasets.length ) {
			canvas.hidden = true;
			emptyState.hidden = false;
			emptyState.textContent = contentViewsTrackerAdmin.emptyChart;
			return;
		}

		var ctx = canvas.getContext( '2d' );
		var ratio = window.devicePixelRatio || 1;
		var width = shell.clientWidth;
		var height = 280;
		var padding = { top: 24, right: 24, bottom: 40, left: 48 };
		var chartWidth = width - padding.left - padding.right;
		var chartHeight = height - padding.top - padding.bottom;
		var maxValue = 0;

		canvas.width = width * ratio;
		canvas.height = height * ratio;
		canvas.style.width = width + 'px';
		canvas.style.height = height + 'px';
		ctx.scale( ratio, ratio );

		chartData.datasets.forEach( function ( dataset ) {
			dataset.data.forEach( function ( point ) {
				maxValue = Math.max( maxValue, point );
			} );
		} );

		maxValue = Math.max( maxValue, 5 );

		ctx.clearRect( 0, 0, width, height );
		ctx.font = '12px Inter, Segoe UI, sans-serif';
		ctx.fillStyle = '#5b667c';
		ctx.strokeStyle = '#d8dfef';
		ctx.lineWidth = 1;

		for ( var step = 0; step <= 4; step++ ) {
			var y = padding.top + ( chartHeight / 4 ) * step;
			var value = Math.round( maxValue - ( maxValue / 4 ) * step );

			ctx.beginPath();
			ctx.moveTo( padding.left, y );
			ctx.lineTo( width - padding.right, y );
			ctx.stroke();
			ctx.fillText( value.toString(), 8, y + 4 );
		}

		var labelStep = Math.max( 1, Math.round( chartData.labels.length / 6 ) );
		chartData.labels.forEach( function ( label, index ) {
			if ( index % labelStep !== 0 && index !== chartData.labels.length - 1 ) {
				return;
			}

			var x = padding.left + ( chartWidth / ( chartData.labels.length - 1 ) ) * index;
			ctx.fillText( label, x - 12, height - 12 );
		} );

		chartData.datasets.forEach( function ( dataset ) {
			ctx.strokeStyle = dataset.color;
			ctx.lineWidth = 2;
			ctx.beginPath();

			dataset.data.forEach( function ( point, index ) {
				var x = padding.left + ( chartWidth / ( dataset.data.length - 1 ) ) * index;
				var y = padding.top + chartHeight - ( point / maxValue ) * chartHeight;

				if ( index === 0 ) {
					ctx.moveTo( x, y );
				} else {
					ctx.lineTo( x, y );
				}
			} );

			ctx.stroke();
		} );

		var legend = document.createElement( 'div' );
		legend.className = 'cvt-chart-legend';

		chartData.datasets.forEach( function ( dataset ) {
			var item = document.createElement( 'span' );
			item.className = 'cvt-chart-legend-item';
			item.innerHTML = '<span class="cvt-chart-swatch" style="background:' + dataset.color + '"></span>' + dataset.label;
			legend.appendChild( item );
		} );

		var existingLegend = shell.querySelector( '.cvt-chart-legend' );
		if ( existingLegend ) {
			existingLegend.remove();
		}

		shell.appendChild( legend );
	}

	function initAppearanceBuilder() {
		var form = document.querySelector( '.cvt-appearance-form' );

		if ( ! form ) {
			return;
		}

		var activeRow = form.querySelector( '.cvt-parts-active' );
		var availableRow = form.querySelector( '.cvt-parts-available' );
		var hiddenInput = form.querySelector( '.cvt-display-elements-input' );
		var labelInput = form.querySelector( '.cvt-preview-label-input' );
		var iconInput = form.querySelector( '.cvt-preview-icon-input' );
		var cssEditor = form.querySelector( '.cvt-css-editor' );
		var htmlOutput = form.querySelector( '.cvt-html-output' );
		var previewFrame = document.querySelector( '.cvt-preview-frame' );
		var copyButton = form.querySelector( '.cvt-copy-shortcode' );
		var shortcodeInput = form.querySelector( '.cvt-shortcode-input' );
		var dragPart = { node: null };

		function escapeHtml( value ) {
			return value
				.replace( /&/g, '&amp;' )
				.replace( /</g, '&lt;' )
				.replace( />/g, '&gt;' )
				.replace( /"/g, '&quot;' );
		}

		function getActiveParts() {
			return Array.prototype.map.call(
				activeRow.querySelectorAll( '.cvt-part-pill' ),
				function ( pill ) {
					return pill.dataset.part;
				}
			);
		}

		function updatePillAction( pill, active ) {
			var button = pill.querySelector( '.cvt-part-pill__action' );
			button.textContent = active ? 'x' : '+';
			button.setAttribute( 'aria-label', active ? 'Remove element' : 'Add element' );
		}

		function syncHiddenInput() {
			hiddenInput.value = JSON.stringify( getActiveParts() );
		}

		function buildPreviewHtml() {
			var label = labelInput.value || 'Views';
			var icon = iconInput.value || contentViewsTrackerAdmin.defaultIconUrl;
			var count = Number( contentViewsTrackerAdmin.sampleCount || 0 ).toLocaleString();
			var parts = {
				icon: icon ? '<span class="content-views-tracker__icon"><img src="' + escapeHtml( icon ) + '" alt="" /></span>' : '',
				label: '<span class="content-views-tracker__label">' + escapeHtml( label ) + '</span>',
				count: '<span class="content-views-tracker__count">' + escapeHtml( count ) + '</span>'
			};
			var html = '';

			getActiveParts().forEach( function ( part ) {
				if ( parts[ part ] ) {
					html += parts[ part ];
				}
			} );

			return html ? '<span class="content-views-tracker">' + html + '</span>' : '';
		}

		function renderPreview() {
			var html = buildPreviewHtml();
			var css = cssEditor.value;
			var doc = '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;padding:32px;background:' + contentViewsTrackerAdmin.previewBackground + ';font:14px/1.5 Inter,Segoe UI,sans-serif;color:#0b1c30} .cvt-preview-wrap{display:flex;align-items:center;justify-content:flex-start;min-height:160px} ' + css + '</style></head><body><div class="cvt-preview-wrap">' + html + '</div></body></html>';

			htmlOutput.value = html;
			previewFrame.srcdoc = doc;
		}

		function movePill( pill, targetRow, beforeNode ) {
			targetRow.insertBefore( pill, beforeNode || null );
			updatePillAction( pill, targetRow === activeRow );
			syncHiddenInput();
			renderPreview();
		}

		function setupPill( pill ) {
			pill.addEventListener( 'dragstart', function () {
				dragPart.node = pill;
				pill.classList.add( 'is-dragging' );
			} );

			pill.addEventListener( 'dragend', function () {
				pill.classList.remove( 'is-dragging' );
			} );

			pill.addEventListener( 'dragover', function ( event ) {
				event.preventDefault();
			} );

			pill.addEventListener( 'drop', function ( event ) {
				event.preventDefault();

				if ( ! dragPart.node || dragPart.node === pill ) {
					return;
				}

				movePill( dragPart.node, pill.parentNode, pill );
			} );

			pill.querySelector( '.cvt-part-pill__action' ).addEventListener( 'click', function () {
				var targetRow = pill.parentNode === activeRow ? availableRow : activeRow;
				movePill( pill, targetRow );
			} );
		}

		[ activeRow, availableRow ].forEach( function ( row ) {
			row.addEventListener( 'dragover', function ( event ) {
				event.preventDefault();
			} );

			row.addEventListener( 'drop', function ( event ) {
				event.preventDefault();

				if ( ! dragPart.node ) {
					return;
				}

				movePill( dragPart.node, row );
			} );
		} );

		Array.prototype.forEach.call( form.querySelectorAll( '.cvt-part-pill' ), setupPill );

		[ labelInput, iconInput, cssEditor ].forEach( function ( input ) {
			input.addEventListener( 'input', renderPreview );
		} );

		copyButton.addEventListener( 'click', function () {
			shortcodeInput.select();
			shortcodeInput.setSelectionRange( 0, shortcodeInput.value.length );
			navigator.clipboard.writeText( shortcodeInput.value ).then( function () {
				copyButton.textContent = contentViewsTrackerAdmin.copiedLabel;
				window.setTimeout( function () {
					copyButton.textContent = contentViewsTrackerAdmin.copyLabel;
				}, 1200 );
			} );
		} );

		syncHiddenInput();
		renderPreview();
	}

	$( function () {
		renderMediaField();
		renderChart();
		initAppearanceBuilder();
		$( window ).on( 'resize', renderChart );
	} );
}( jQuery ) );

