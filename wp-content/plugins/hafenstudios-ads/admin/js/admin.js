( function ( $ ) {
	'use strict';

	$( function () {
		var $placement = $( '#adjet-placement' );
		var $paragraphRow = $( '.adjet-row-paragraph' );
		var $infeedRow = $( '.adjet-row-infeed' );
		var editor;
		var $adType = $( 'input[name="block[ad_type]"]' );
		var $codeRow = $( '.adjet-row-code' );
		var $adsenseRow = $( '.adjet-row-adsense' );

		// Keep third-party promotional notices out of the Adjet brand bar if another plugin injects them late.
		$( '.adjet-topbar .notice, .adjet-topbar .updated, .adjet-topbar .error' ).each( function () {
			$( this ).insertAfter( '.adjet-topbar' );
		} );



		function currentAdType() {
			var $checked = $( 'input[name="block[ad_type]"]:checked' );
			return $checked.length ? $checked.val() : 'html';
		}

		function toggleAdType() {
			if ( 'adsense' === currentAdType() ) {
				$codeRow.hide();
				$adsenseRow.show();
				var client = $( 'input[name="block[adsense_client]"]' );
				if ( client.length && ! client.val() && window.ADJET_ADMIN && window.ADJET_ADMIN.defaultAdsenseClient ) {
					client.val( window.ADJET_ADMIN.defaultAdsenseClient );
				}
			} else {
				$codeRow.show();
				$adsenseRow.hide();
			}
			updatePreview();
		}

		function toggleParagraph() {
			var placement = $placement.val();
			var isOverlay = 'overlay' === placement;

			// Bei Overlay/Popup sind Inhalts-Platzierungsfelder irrelevant.
			$( '.adjet-inline-only' ).toggle( ! isOverlay );
			$( '.adjet-overlay-hint' ).toggle( isOverlay );

			if ( 'after_paragraph' === placement ) {
				$paragraphRow.show();
			} else {
				$paragraphRow.hide();
			}

			// In-Feed: das N-Feld nur zeigen, wenn „Zwischen Beiträgen" gewählt ist.
			if ( 'between_posts' === placement ) {
				$infeedRow.show();
			} else {
				$infeedRow.hide();
			}
		}

		function updatePreview() {
			var $code = $( '#adjet-code' );
			var $preview = $( '#adjet-live-preview' );
			var code = '';

			if ( editor && editor.codemirror ) {
				code = editor.codemirror.getValue();
			} else {
				code = $code.val() || '';
			}

			if ( ! $preview.length ) {
				return;
			}

			if ( 'adsense' === currentAdType() ) {
				var pub = $( 'input[name="block[adsense_client]"]' ).val() || ( window.ADJET_ADMIN && window.ADJET_ADMIN.defaultAdsenseClient ) || '';
				var slot = $( 'input[name="block[adsense_slot]"]' ).val() || '';
				if ( ! pub || ! slot ) {
					$preview.html( '<span class="adjet-preview-empty">Publisher-ID und Slot-ID eintragen — dann ist der AdSense-Code fertig.</span>' );
					return;
				}
				$preview.html( '<div class="adjet-adsense-mock"><strong>AdSense Responsive Ad</strong><span>' + pub.replace( /</g, '&lt;' ) + ' · Slot ' + slot.replace( /</g, '&lt;' ) + '</span></div>' );
				return;
			}

			if ( ! code.trim() ) {
				$preview.html( '<span class="adjet-preview-empty">Preview appears here as soon as ad code is added.</span>' );
				return;
			}

			// Safe enough for admin-only preview. Scripts are deliberately not executed in this preview box.
			$preview.html( code.replace( /<script[\s\S]*?<\/script>/gi, '<div class="adjet-preview-script">JavaScript code saved — hidden in preview.</div>' ) );
		}

		if ( $placement.length ) {
			toggleParagraph();
			$placement.on( 'change', toggleParagraph );
		}

		// Einklappbarer „Erweitert"-Bereich (Apple-Prinzip: standardmäßig zu).
		( function () {
			var $toggle = $( '.adjet-adv-toggle' );
			if ( ! $toggle.length ) {
				return;
			}
			var $rows = $( '.adjet-advanced-row, .adjet-assist-advanced' );

			function setAdv( open ) {
				$toggle.attr( 'aria-expanded', open ? 'true' : 'false' ).toggleClass( 'is-open', open );
				$rows.toggle( open );
			}

			// Automatisch aufklappen, wenn schon eine Nicht-Standard-Einstellung gesetzt ist.
			var expand = false;
			$rows.find( 'input[type="checkbox"]' ).each( function () {
				if ( this.checked && 'block[amp_disable]' !== this.name ) {
					expand = true;
				}
			} );
			$rows.find( 'input[type="number"], input[type="text"]' ).each( function () {
				var v = ( this.value || '' ).replace( /\s/g, '' );
				if ( '' !== v && '0' !== v ) {
					expand = true;
				}
			} );

			setAdv( expand );
			$toggle.on( 'click', function () {
				setAdv( 'true' !== $toggle.attr( 'aria-expanded' ) );
			} );
		} )();

		if ( $adType.length ) {
			toggleAdType();
			$adType.on( 'change', toggleAdType );
			$( 'input[name="block[adsense_client]"], input[name="block[adsense_slot]"], select[name="block[adsense_format]"]' ).on( 'input change', updatePreview );
		}

		if ( window.wp && window.wp.codeEditor && window.ADJET_ADMIN && window.ADJET_ADMIN.codeEditor && $( '#adjet-code' ).length ) {
			editor = window.wp.codeEditor.initialize( 'adjet-code', window.ADJET_ADMIN.codeEditor );
			if ( editor && editor.codemirror ) {
				editor.codemirror.on( 'change', updatePreview );
			}
		}

		$( '#adjet-code' ).on( 'input', updatePreview );
		updatePreview();

		$( '.adjet-delete' ).on( 'click', function ( e ) {
			if ( ! window.confirm( ( window.ADJET_ADMIN && window.ADJET_ADMIN.confirmDelete ) || 'Really delete this ad block?' ) ) {
				e.preventDefault();
			}
		} );

		$( '.adjet-shortcode-pill' ).on( 'click', function () {
			var $button = $( this );
			var shortcode = $button.data( 'shortcode' );
			if ( ! shortcode ) {
				return;
			}
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( shortcode ).then( function () {
					var oldText = $button.text();
					$button.text( ( window.ADJET_ADMIN && window.ADJET_ADMIN.copied ) || 'Copied ✓' );
					window.setTimeout( function () {
						$button.text( oldText );
					}, 1200 );
				} );
			}
		} );

		// KI-Vorschläge (BYOK Claude): ein Call füllt die Textfelder als Vorschlag.
		( function () {
			var $btn = $( '#adjet-ai-suggest' );
			if ( ! $btn.length || ! window.ADJET_ADMIN || ! window.ADJET_ADMIN.ajaxUrl ) {
				return;
			}
			var $status = $( '#adjet-ai-status' );
			var $form = $( '#adjet-assistant-form' );

			$btn.on( 'click', function () {
				var template = $btn.data( 'template' );
				var brief = $( '#adjet-ai-brief' ).val() || '';

				$btn.prop( 'disabled', true ).addClass( 'is-busy' );
				$status.removeClass( 'is-error' ).text( window.ADJET_ADMIN.aiThinking || 'Die KI denkt nach …' );

				$.post( window.ADJET_ADMIN.ajaxUrl, {
					action: 'adjet_ai_suggest',
					nonce: window.ADJET_ADMIN.aiNonce,
					template: template,
					brief: brief
				} ).done( function ( res ) {
					if ( res && res.success && res.data && res.data.fields ) {
						var count = 0;
						$.each( res.data.fields, function ( key, value ) {
							var $field = $form.find( '[name="block[fields][' + key + ']"]' );
							if ( $field.length ) {
								$field.val( value ).trigger( 'input' ).trigger( 'change' );
								count++;
							}
						} );
						$status.text( count ? ( '✓ ' + count ) : '' );
					} else {
						var msg = ( res && res.data && res.data.message ) ? res.data.message : ( window.ADJET_ADMIN.aiError || 'Fehler' );
						$status.addClass( 'is-error' ).text( msg );
					}
				} ).fail( function ( xhr ) {
					var msg = ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message )
						? xhr.responseJSON.data.message
						: ( window.ADJET_ADMIN.aiError || 'Fehler' );
					$status.addClass( 'is-error' ).text( msg );
				} ).always( function () {
					$btn.prop( 'disabled', false ).removeClass( 'is-busy' );
				} );
			} );
		} )();

		// Verbindungstest fuer den gespeicherten Claude-Key (Settings, N3).
		( function () {
			var $btn = $( '#adjet-ai-test' );
			if ( ! $btn.length || ! window.ADJET_ADMIN || ! window.ADJET_ADMIN.ajaxUrl ) {
				return;
			}
			var $out = $( '#adjet-ai-test-result' );

			$btn.on( 'click', function () {
				$btn.prop( 'disabled', true );
				$out.removeClass( 'is-error' ).text( window.ADJET_ADMIN.aiThinking || '…' );

				$.post( window.ADJET_ADMIN.ajaxUrl, {
					action: 'adjet_ai_test',
					nonce: window.ADJET_ADMIN.aiTestNonce
				} ).done( function ( res ) {
					if ( res && res.success && res.data && res.data.message ) {
						$out.text( '✓ ' + res.data.message );
					} else {
						$out.addClass( 'is-error' ).text( ( res && res.data && res.data.message ) || ( window.ADJET_ADMIN.aiError || 'Error' ) );
					}
				} ).fail( function ( xhr ) {
					var msg = ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message )
						? xhr.responseJSON.data.message
						: ( window.ADJET_ADMIN.aiError || 'Error' );
					$out.addClass( 'is-error' ).text( msg );
				} ).always( function () {
					$btn.prop( 'disabled', false );
				} );
			} );
		} )();

		// Alt-Text-Vorschlag via Vision am Bildfeld des Assistenten (F3).
		( function () {
			var $btn = $( '.adjet-ai-alt' );
			if ( ! $btn.length || ! window.ADJET_ADMIN || ! window.ADJET_ADMIN.ajaxUrl ) {
				return;
			}
			var $form = $( '#adjet-assistant-form' );

			$btn.on( 'click', function () {
				var $b = $( this );
				var $status = $b.closest( '.adjet-ai-alt-row' ).find( '.adjet-ai-status' );
				var img = $form.find( '[name="block[fields][' + $b.data( 'source' ) + ']"]' ).val() || '';
				var $target = $form.find( '[name="block[fields][' + $b.data( 'target' ) + ']"]' );

				$b.prop( 'disabled', true );
				$status.removeClass( 'is-error' ).text( window.ADJET_ADMIN.aiThinking || '…' );

				$.post( window.ADJET_ADMIN.ajaxUrl, {
					action: 'adjet_ai_alt',
					nonce: window.ADJET_ADMIN.aiAltNonce,
					image: img
				} ).done( function ( res ) {
					if ( res && res.success && res.data && res.data.alt ) {
						$target.val( res.data.alt ).trigger( 'input' ).trigger( 'change' );
						$status.text( '✓' );
					} else {
						$status.addClass( 'is-error' ).text( ( res && res.data && res.data.message ) || ( window.ADJET_ADMIN.aiError || 'Error' ) );
					}
				} ).fail( function ( xhr ) {
					var msg = ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message )
						? xhr.responseJSON.data.message
						: ( window.ADJET_ADMIN.aiError || 'Error' );
					$status.addClass( 'is-error' ).text( msg );
				} ).always( function () {
					$b.prop( 'disabled', false );
				} );
			} );
		} )();

		// Statistik-Einordnung durch die KI (Statistik-Seite, F4).
		( function () {
			var $btn = $( '#adjet-ai-stats' );
			if ( ! $btn.length || ! window.ADJET_ADMIN || ! window.ADJET_ADMIN.ajaxUrl ) {
				return;
			}
			var $status = $( '#adjet-ai-stats-status' );
			var $result = $( '#adjet-ai-stats-result' );

			$btn.on( 'click', function () {
				$btn.prop( 'disabled', true );
				$status.removeClass( 'is-error' ).text( window.ADJET_ADMIN.aiThinking || '…' );
				$result.hide();

				$.post( window.ADJET_ADMIN.ajaxUrl, {
					action: 'adjet_ai_stats',
					nonce: window.ADJET_ADMIN.aiStatsNonce
				} ).done( function ( res ) {
					if ( res && res.success && res.data && res.data.text ) {
						$status.text( '' );
						$result.text( res.data.text ).show();
					} else {
						$status.addClass( 'is-error' ).text( ( res && res.data && res.data.message ) || ( window.ADJET_ADMIN.aiError || 'Error' ) );
					}
				} ).fail( function ( xhr ) {
					var msg = ( xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message )
						? xhr.responseJSON.data.message
						: ( window.ADJET_ADMIN.aiError || 'Error' );
					$status.addClass( 'is-error' ).text( msg );
				} ).always( function () {
					$btn.prop( 'disabled', false );
				} );
			} );
		} )();

		// Live-Vorschau im Assistenten: AdSense-Mock bzw. Blueprint-Platzhalter live ersetzen.
		( function () {
			if ( ! window.ADJET_ASSIST ) {
				return;
			}
			var assist = window.ADJET_ASSIST;
			var mapper = assist.mapper;
			var i18n = assist.i18n || {};
			var form = document.getElementById( 'adjet-assistant-form' );
			var prev = document.getElementById( 'adjet-assistant-preview' );
			if ( ! form || ! prev ) {
				return;
			}
			function esc( s ) { var d = document.createElement( 'div' ); d.textContent = ( s == null ) ? '' : s; return d.innerHTML; }
			function val( key ) { var el = form.querySelector( '[name="block[fields][' + key + ']"]' ); return el ? el.value : ''; }

			if ( 'settings' === mapper ) {
				// AdSense-Mapper: repräsentative Beispiel-Anzeige (kein Live-Skript).
				var sizes = {
					auto:       [ '100%', 90, i18n.autoResponsive || 'Auto / responsiv' ],
					rectangle:  [ '300px', 250, 'Rectangle · 300×250' ],
					horizontal: [ '320px', 100, 'Horizontal · 320×100' ],
					vertical:   [ '180px', 320, 'Vertical · 160×600' ],
					in_article: [ '100%', 250, 'In-article · fluid' ],
					multiplex:  [ '100%', 280, 'Multiplex · autorelaxed' ]
				};
				var tag = i18n.anzeige || 'Anzeige';
				function render() {
					var client = val( 'client' ) || 'ca-pub-XXXXXXXXXXXXXXXX';
					var slot   = val( 'slot' ) || 'XXXXXXXXXX';
					var fmt    = val( 'format' ) || 'auto';
					var s      = sizes[ fmt ] || sizes.auto;
					prev.innerHTML =
						'<div class="ajt-ad-mock" style="width:' + s[0] + ';height:' + s[1] + 'px">' +
						'<span class="ajt-ad-mock__tag">' + esc( tag ) + '</span>' +
						'<span class="ajt-ad-mock__brand">Google AdSense</span>' +
						'<span class="ajt-ad-mock__meta">' + esc( client ) + ' · Slot ' + esc( slot ) + '</span>' +
						'<span class="ajt-ad-mock__fmt">' + esc( s[2] ) + '</span>' +
						'</div>';
				}
				form.addEventListener( 'input', render );
				form.addEventListener( 'change', render );
				render();
				return;
			}

			// blueprint-Mapper: Platzhalter im HTML-Blueprint live ersetzen.
			var bp = assist.blueprint || '';
			var fields = assist.fields || [];
			function renderBp() {
				var html = bp;
				// K1: {{cookie_image}} ist berechnet, aufgelöst aus dem GEWÄHLTEN Radio
				// (val() träfe nur das erste), leer bei none/unbekannt.
				if ( html.indexOf( '{{cookie_image}}' ) !== -1 ) {
					var checked = form.querySelector( '[name="block[fields][cookie_style]"]:checked' );
					var style = checked ? checked.value : '';
					var img = '';
					if ( ( assist.cookieStyles || [] ).indexOf( style ) !== -1 ) {
						img = '<img src="' + assist.cookieBase + 'cookie-' + style + '.webp" alt="" aria-hidden="true" width="120" height="80" decoding="async" style="flex:none;width:clamp(56px,12vw,120px);height:auto">';
					}
					html = html.split( '{{cookie_image}}' ).join( img );
				}
				fields.forEach( function ( f ) {
					var v = val( f.key );
					var safe;
					if ( f.type === 'url' ) { safe = String( v ).replace( /"/g, '%22' ); }
					else if ( f.type === 'farbe' ) { safe = /^#[0-9a-fA-F]{3,8}$/.test( v ) ? v : '#14a08c'; }
					else if ( f.type === 'textarea' ) { safe = esc( v ).replace( /\n/g, '<br>' ); }
					else if ( f.type === 'zahl' ) { safe = ( parseInt( v, 10 ) || 0 ).toString(); }
					else { safe = esc( v ); }
					html = html.split( '{{' + f.key + '}}' ).join( safe );
				} );
				html = html.replace( /<script[\s\S]*?<\/script>/gi, '' );
				prev.innerHTML = html;
				prev.querySelectorAll( '[style*="display:none"]' ).forEach( function ( el ) { el.style.display = 'flex'; } );
			}
			form.addEventListener( 'input', renderBp );
			form.addEventListener( 'change', renderBp );
			renderBp();
		} )();
	} );
} )( jQuery );
