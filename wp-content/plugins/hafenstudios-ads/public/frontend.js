( function () {
	'use strict';

	var CFG = window.ADJET_CFG || {};

	/**
	 * Tracking-Body abschicken. sendBeacon bevorzugt: blockiert das Entladen
	 * der Seite nicht. Kein Nonce: der wäre auf page-gecachten Seiten nach
	 * 12-24 h abgelaufen, der Server sichert stattdessen per Whitelist,
	 * ID-Prüfung und Rate-Limit ab.
	 */
	function send( body ) {
		if ( navigator.sendBeacon ) {
			navigator.sendBeacon( CFG.ajax, body );
		} else {
			fetch( CFG.ajax, { method: 'POST', body: body, keepalive: true } ).catch( function () {} );
		}
	}

	/**
	 * Einzelnes Event ans Backend melden (Klick).
	 */
	function track( blockId, event ) {
		if ( ! blockId || ! CFG.ajax ) {
			return;
		}
		var body = new URLSearchParams();
		body.append( 'action', 'adjet_track' );
		body.append( 'block_id', blockId );
		body.append( 'event', event );
		send( body );
	}

	/**
	 * Impressionen bündeln: EIN Beacon pro Seite mit allen sichtbaren
	 * Block-IDs statt ein Request je Anzeige. Gesendet wird, sobald der
	 * Browser Luft hat; pagehide fängt Nachzügler (z. B. Lazy-Ads kurz vor
	 * dem Verlassen) ab.
	 */
	var imprQueue     = [];
	var imprScheduled = false;

	function flushImpressions() {
		imprScheduled = false;
		if ( ! imprQueue.length || ! CFG.ajax ) {
			return;
		}
		var body = new URLSearchParams();
		body.append( 'action', 'adjet_track' );
		body.append( 'event', 'impression' );
		body.append( 'block_ids', imprQueue.join( ',' ) );
		imprQueue = [];
		send( body );
	}

	function queueImpression( blockId ) {
		if ( ! blockId ) {
			return;
		}
		imprQueue.push( blockId );
		if ( imprScheduled ) {
			return;
		}
		imprScheduled = true;
		if ( window.requestIdleCallback ) {
			window.requestIdleCallback( flushImpressions, { timeout: 2000 } );
		} else {
			window.setTimeout( flushImpressions, 1000 );
		}
	}

	window.addEventListener( 'pagehide', flushImpressions );

	/**
	 * Frequency capping, stored per browser in localStorage day keys.
	 * No key survives into the next day, so nothing needs cleaning up.
	 * localStorage can be unavailable (private mode, blocked storage);
	 * in that case the cap simply does not apply, which matches the
	 * behaviour before the cap existed.
	 */
	function todayKey() {
		var d = new Date();
		return d.getFullYear() + '-' + ( d.getMonth() + 1 ) + '-' + d.getDate();
	}

	function cappedToday( blockId, kind ) {
		if ( ! blockId ) {
			return false;
		}
		try {
			return window.localStorage.getItem( 'adjet_' + kind + '_' + blockId ) === todayKey();
		} catch ( e ) {
			return false;
		}
	}

	function markCap( blockId, kind ) {
		if ( ! blockId ) {
			return;
		}
		try {
			window.localStorage.setItem( 'adjet_' + kind + '_' + blockId, todayKey() );
		} catch ( e ) {}
	}

	/**
	 * Block id an element belongs to (empty for markup outside adjet blocks).
	 */
	function blockIdOf( el ) {
		var ad = el.closest ? el.closest( '.adjet-ad' ) : null;
		return ad && ad.dataset.adjetId ? ad.dataset.adjetId : '';
	}

	/**
	 * Ganze Cookie-Zeile "name=wert" finden (oder '').
	 */
	function cookieRow( name ) {
		return document.cookie.split( '; ' ).find( function ( row ) {
			return row.indexOf( name + '=' ) === 0;
		} ) || '';
	}

	/**
	 * Prüfen, ob die Consent-Bedingung erfüllt ist.
	 */
	function hasConsent() {
		// Externes CMP konfiguriert: gegen das eingestellte Cookie prüfen.
		if ( CFG.consentCookie ) {
			var match = cookieRow( CFG.consentCookie );
			if ( ! match ) {
				return false;
			}
			if ( ! CFG.consentValue ) {
				return true; // Cookie vorhanden reicht.
			}
			return match.indexOf( CFG.consentValue ) !== -1;
		}
		// Eingebauter Adjet-Consent-Banner aktiv: auf adjet_consent=granted warten.
		if ( CFG.builtinConsentActive ) {
			return cookieRow( 'adjet_consent' ).indexOf( 'granted' ) !== -1;
		}
		// Kein Gating konfiguriert.
		return true;
	}

	/**
	 * Den im <template> abgelegten Code in das Slot-Element einsetzen
	 * und enthaltene <script>-Tags ausführbar machen.
	 */
	function activate( ad ) {
		if ( ad.dataset.adjetActivated === '1' ) {
			return;
		}
		var tpl  = ad.querySelector( '.adjet-ad__code' );
		var slot = ad.querySelector( '.adjet-ad__slot' );
		if ( ! tpl || ! slot ) {
			return;
		}

		var frag = tpl.content ? tpl.content.cloneNode( true ) : null;
		if ( frag ) {
			slot.appendChild( frag );
		} else {
			slot.innerHTML = tpl.innerHTML;
		}

		// Scripts re-injizieren, damit sie tatsächlich laufen.
		slot.querySelectorAll( 'script' ).forEach( function ( old ) {
			var s = document.createElement( 'script' );
			Array.prototype.forEach.call( old.attributes, function ( a ) {
				s.setAttribute( a.name, a.value );
			} );
			s.textContent = old.textContent;
			old.parentNode.replaceChild( s, old );
		} );

		// AdSense-Einheiten, Countdowns und Overlay-Trigger im nachgeladenen Code
		// anstoßen (Lazy/Consent): Inhalte aus dem <template> waren beim init()-
		// Lauf von overlays() unsichtbar – ohne Nachverdrahtung bliebe z. B. ein
		// consent-pflichtiges Popup für immer display:none.
		pushAds( slot );
		countdowns( slot );
		wireOverlays( slot );

		ad.dataset.adjetActivated = '1';
		// Auch aktivierte Blöcke (Lazy/Consent) zählen erst bei echter
		// Sichtbarkeit - der Lazy-Observer feuert schon 200px vorher.
		observeImpression( ad );
	}

	/**
	 * Rotationsgruppen cache-fest im Browser entscheiden. Der Server rendert
	 * ALLE Varianten einer Gruppe (erste sichtbar, Rest display:none als
	 * Fail-open ohne JS); hier fällt die gewichtete Zufallswahl. Verlierer
	 * fliegen aus dem DOM, BEVOR Impressionen und Observer verdrahtet werden -
	 * es zählt also genau eine Variante.
	 */
	function chooseVariants() {
		document.querySelectorAll( '.adjet-group' ).forEach( function ( group ) {
			var variants = Array.prototype.slice.call( group.querySelectorAll( '.adjet-ad' ) );
			if ( ! variants.length ) {
				return;
			}
			var total   = 0;
			var weights = variants.map( function ( v ) {
				var w = parseInt( v.getAttribute( 'data-adjet-weight' ) || '10', 10 );
				w = w > 0 ? w : 1;
				total += w;
				return w;
			} );
			var roll   = Math.random() * total;
			var winner = 0;
			for ( var i = 0; i < variants.length; i++ ) {
				roll -= weights[ i ];
				if ( roll < 0 ) {
					winner = i;
					break;
				}
			}
			variants.forEach( function ( v, idx ) {
				if ( idx === winner ) {
					v.style.display = '';
				} else if ( v.parentNode ) {
					v.parentNode.removeChild( v );
				}
			} );
		} );
	}

	/**
	 * Impression buchen. Guard: per CSS versteckte Blöcke (display:none im
	 * Pfad bedeutet offsetParent === null) buchen nie - eine Anzeige, die
	 * niemand sehen kann, ist keine Impression.
	 */
	function bookImpression( ad ) {
		if ( ad.dataset.adjetImpressed === '1' || null === ad.offsetParent ) {
			return;
		}
		// An undecided rotation group must never book: only the variant that
		// survives chooseVariants() counts. init() already runs the choice
		// before any observer, this guard makes the rule hold on EVERY path
		// that may ever reach here (lazy, consent, overlays, future callers).
		var group = ad.closest ? ad.closest( '.adjet-group' ) : null;
		if ( group && group.querySelectorAll( '.adjet-ad' ).length > 1 ) {
			return;
		}
		ad.dataset.adjetImpressed = '1';
		if ( ad.dataset.adjetTrack === '1' ) {
			queueImpression( ad.dataset.adjetId );
		}
	}

	/**
	 * Impression erst buchen, wenn die Anzeige tatsächlich sichtbar ist:
	 * IntersectionObserver mit halber Fläche im Viewport (threshold 0.5).
	 * Bis 2.0.0 zählte jeder gerenderte Block sofort, auch weit unterhalb
	 * des Viewports. Fallback ohne IntersectionObserver: sofort buchen wie
	 * bisher (der offsetParent-Guard in bookImpression greift trotzdem).
	 */
	var imprObserver = null;

	function observeImpression( ad ) {
		if ( ad.dataset.adjetImpressed === '1' ) {
			return;
		}
		if ( ! ( 'IntersectionObserver' in window ) ) {
			bookImpression( ad );
			return;
		}
		if ( ! imprObserver ) {
			imprObserver = new IntersectionObserver( function ( entries, obs ) {
				entries.forEach( function ( entry ) {
					if ( ! entry.isIntersecting ) {
						return;
					}
					// A target without any area reports isIntersecting=true the
					// moment it touches the viewport (ratio 0, the 0.5 threshold
					// never applies to it). That is how invisible overlay wrappers
					// sitting in the footer collected thousands of impressions.
					// No area means nobody saw anything: skip WITHOUT unobserving,
					// an ad that gains size later (image load, overlay opening)
					// fires a fresh entry and books then.
					var rect = entry.boundingClientRect;
					if ( rect.width <= 0 || rect.height <= 0 ) {
						return;
					}
					obs.unobserve( entry.target );
					// The observed node may be an overlay's inner element,
					// the impression always belongs to the wrapper.
					var wrap = entry.target.closest ? entry.target.closest( '.adjet-ad' ) : null;
					bookImpression( wrap || entry.target );
				} );
			}, { threshold: 0.5 } );
		}
		imprObserver.observe( impressionTarget( ad ) );
	}

	/**
	 * Pick what the observer has to watch so that "visible" is true.
	 * An overlay is position:fixed against the window, while its wrapper stays
	 * where it was inserted in the flow and has no height at all (wp_footer
	 * puts it at the very end of the document). A zero-area target only
	 * intersects the viewport once the visitor scrolls all the way down, so
	 * overlay impressions would almost never be booked. Watch the visible
	 * inner element instead. If the fixed positioning sits deeper inside the
	 * markup we keep the wrapper, which counts as before and never wrongly.
	 */
	function impressionTarget( ad ) {
		// Every direct child, not only the first: custom overlay code often
		// starts with a <style> or <script> tag, and checking just that first
		// child sent the observer back to the zero-area wrapper while the
		// actual fixed overlay sat one sibling further. getComputedStyle
		// reports the declared position even while the element is
		// display:none, so a hidden popup is found here and only ever books
		// once it is really opened.
		var inners = ad.querySelectorAll( '.adjet-ad__slot > *, .adjet-ad__code > *' );
		var first  = null;
		for ( var i = 0; i < inners.length; i++ ) {
			var tag = inners[ i ].tagName;
			if ( 'STYLE' === tag || 'SCRIPT' === tag || 'TEMPLATE' === tag || 'LINK' === tag ) {
				continue;
			}
			if ( ! first ) {
				first = inners[ i ];
			}
			if ( 'fixed' === window.getComputedStyle( inners[ i ] ).position ) {
				return inners[ i ];
			}
		}
		// No fixed child, but a wrapper without any area: the fixed element sits
		// deeper inside custom markup. Watching the flat wrapper would never
		// book honestly, so watch the first real child instead (same rule as
		// the paid line).
		if ( first && ! ad.offsetWidth && ! ad.offsetHeight ) {
			return first;
		}
		return ad;
	}

	/**
	 * AdSense-Loader nachladen, wenn der Server ihn wegen Consent-Pflicht
	 * nicht direkt enqueued hat (CFG.adsenseLoader). Wird erst aufgerufen,
	 * wenn eine AdSense-Einheit tatsächlich aktiviert wird - also nach
	 * erteilter Einwilligung, denn vorher bleibt ihr Code im <template>.
	 */
	var adsenseInjected = false;

	function loadAdsense() {
		// Block-Loader und Auto-Ads-Loader sind dieselbe URL je Publisher;
		// welcher von beiden gesetzt ist, hängt nur an der Konstellation.
		var src = CFG.adsenseLoader || CFG.autoAdsLoader;
		if ( adsenseInjected || ! src ) {
			return;
		}
		adsenseInjected = true;
		var s = document.createElement( 'script' );
		s.async = true;
		s.src = src;
		s.crossOrigin = 'anonymous';
		document.head.appendChild( s );
	}

	/**
	 * AdSense: pro <ins>-Element genau einmal push() aufrufen.
	 * Ersetzt das frühere Inline-Script; der AdSense-Loader wird via wp_enqueue_script geladen
	 * (bzw. bei Consent-Pflicht oben per loadAdsense nachinjiziert).
	 */
	function pushAds( root ) {
		var scope = root || document;
		scope.querySelectorAll( 'ins.adsbygoogle' ).forEach( function ( ins ) {
			if ( ins.getAttribute( 'data-adjet-pushed' ) ) {
				return;
			}
			// Loader nur für Adjet-eigene Einheiten nachladen: Fremd-Einheiten
			// (Theme, manuell eingefügter Code) dürfen den Consent-Pfad nicht
			// umgehen – wer sie einbaut, lädt den Loader selbst.
			if ( ins.closest( '.adjet-ad' ) ) {
				loadAdsense();
			}
			ins.setAttribute( 'data-adjet-pushed', '1' );
			try {
				( window.adsbygoogle = window.adsbygoogle || [] ).push( {} );
			} catch ( e ) {}
		} );
	}

	/**
	 * Countdown-Banner: Zielzeit aus data-adjet-countdown lesen, einmal pro
	 * Sekunde aktualisieren, nach Ablauf das ganze Banner ausblenden. Geparst
	 * wird im Browser (Ortszeit des Besuchers) – für ein Urgency-Banner genau
	 * genug, ein Server-Abgleich lohnt den Aufwand nicht.
	 */
	function countdowns( root ) {
		( root || document ).querySelectorAll( '[data-adjet-countdown]' ).forEach( function ( el ) {
			if ( el.dataset.adjetCdBound === '1' ) {
				return;
			}
			el.dataset.adjetCdBound = '1';
			var out = el.querySelector( '.ajt-cd-timer' );
			// 'T' statt Leerzeichen: "2026-12-31 18:00" parst sonst nicht in jedem Browser.
			var target = Date.parse( ( el.getAttribute( 'data-adjet-countdown' ) || '' ).replace( ' ', 'T' ) );
			if ( ! out || isNaN( target ) ) {
				return; // Ohne gültiges Zieldatum bleibt das Banner einfach statisch.
			}
			var timer;
			var pad = function ( n ) { return ( n < 10 ? '0' : '' ) + n; };
			var tick = function () {
				var s = Math.floor( ( target - Date.now() ) / 1000 );
				if ( s <= 0 ) {
					window.clearInterval( timer );
					// Abgelaufen: das komplette Banner (samt Wrapper) ausblenden.
					var wrap = el.closest ? el.closest( '.adjet-ad' ) : null;
					( wrap || el ).style.display = 'none';
					return;
				}
				var d    = Math.floor( s / 86400 );
				var rest = pad( Math.floor( s % 86400 / 3600 ) ) + ':' + pad( Math.floor( s % 3600 / 60 ) ) + ':' + pad( s % 60 );
				out.textContent = d > 0 ? d + 'd ' + rest : rest;
			};
			timer = window.setInterval( tick, 1000 );
			tick();
		} );
	}

	/**
	 * Overlays (Popup/Exit-Intent/Consent) verdrahten.
	 * Ersetzt die früheren Inline-Scripts der Vorlagen.
	 */
	/**
	 * Einblende-Trigger (Popup-Delay, Exit-Intent) für einen Teilbaum verdrahten.
	 * Läuft einmal bei init() über das Dokument und je einmal pro activate()
	 * über den frisch eingesetzten Slot – Template-Inhalte sind beim init()-Lauf
	 * noch nicht im DOM. Die Teilbäume sind disjunkt, doppelte Verdrahtung ist
	 * also ausgeschlossen.
	 */
	function wireOverlays( root ) {
		// Frequency cap for triggered overlays: once per day and browser, and
		// a close silences the block for the rest of the day. Without the cap
		// every page view fired the popup again.
		var notCapped = function ( el ) {
			var id = blockIdOf( el );
			return ! cappedToday( id, 'shown' ) && ! cappedToday( id, 'closed' );
		};

		// Verzögerte Popups.
		root.querySelectorAll( '[data-adjet-popup]' ).forEach( function ( el ) {
			if ( ! notCapped( el ) ) {
				return;
			}
			var secs = parseInt( el.getAttribute( 'data-adjet-delay' ) || '0', 10 );
			window.setTimeout( function () {
				el.style.display = 'flex';
				markCap( blockIdOf( el ), 'shown' );
			}, ( secs > 0 ? secs : 0 ) * 1000 );
		} );

		// Exit-Intent: beim Verlassen nach oben einmal einblenden.
		var exits = Array.prototype.slice.call( root.querySelectorAll( '[data-adjet-exit]' ) ).filter( notCapped );
		if ( exits.length ) {
			var exitShown = false;
			document.addEventListener( 'mouseout', function ( e ) {
				if ( exitShown || e.clientY > 0 || e.relatedTarget ) {
					return;
				}
				exitShown = true;
				exits.forEach( function ( el ) {
					el.style.display = 'flex';
					markCap( blockIdOf( el ), 'shown' );
				} );
			} );
		}
	}

	function overlays() {
		wireOverlays( document );

		// Consent-Banner: Cookie prüfen, Buttons verdrahten, Consent Mode v2 aktualisieren.
		document.querySelectorAll( '[data-adjet-consent-banner]' ).forEach( function ( b ) {
			if ( cookieRow( 'adjet_consent' ) ) {
				if ( b.parentNode ) { b.parentNode.removeChild( b ); }
				return;
			}
			window.dataLayer = window.dataLayer || [];
			var gtag = function () { window.dataLayer.push( arguments ); };
			b.addEventListener( 'click', function ( e ) {
				var t = e.target.closest ? e.target.closest( '[data-ajt-consent]' ) : null;
				if ( ! t ) { return; }
				var ok = t.getAttribute( 'data-ajt-consent' ) === 'allow';
				document.cookie = 'adjet_consent=' + ( ok ? 'granted' : 'denied' ) + ';path=/;max-age=31536000;SameSite=Lax';
				gtag( 'consent', 'update', {
					ad_storage: ok ? 'granted' : 'denied',
					ad_user_data: ok ? 'granted' : 'denied',
					ad_personalization: ok ? 'granted' : 'denied',
					analytics_storage: ok ? 'granted' : 'denied'
				} );
				document.dispatchEvent( new Event( 'adjet:consent-updated' ) );
				if ( b.parentNode ) { b.parentNode.removeChild( b ); }
			} );
		} );
	}

	function init() {
		// Rotationsgruppen ZUERST entscheiden: erst wenn die Verlierer aus dem
		// DOM sind, werden Impressionen, Lazy-Observer, AdSense und Countdowns
		// verdrahtet - so zählt genau eine Variante genau einmal.
		chooseVariants();

		// Auto Ads hinter dem eingebauten Consent-Banner: der Server enqueued
		// den Loader dann nicht mehr, wir injizieren ihn nach (bzw. bei schon
		// erteilter) Einwilligung – unabhängig davon, ob die Seite eigene
		// Adjet-Blöcke hat, denn Google platziert bei Auto Ads selbst.
		if ( CFG.autoAdsLoader ) {
			if ( hasConsent() ) {
				loadAdsense();
			} else {
				document.addEventListener( 'adjet:consent-updated', function () {
					if ( hasConsent() ) { loadAdsense(); }
				} );
			}
		}

		var ads = Array.prototype.slice.call( document.querySelectorAll( '.adjet-ad' ) );
		if ( ! ads.length ) {
			return;
		}

		var consentOk = hasConsent();

		// Klick-Tracking (Delegation).
		// Only real interactions count: links, buttons and submit controls.
		// Clicking into an e-mail field, correcting a typo or closing an
		// overlay is not an ad click; counting those drove opt-in blocks to a
		// CTR above 100 percent. And one click per block and page view:
		// three taps on the same button are one decision, not three.
		var clickedBlocks = {};
		document.addEventListener( 'click', function ( e ) {
			var ad = e.target.closest ? e.target.closest( '.adjet-ad' ) : null;
			if ( ! ad || ! ad.dataset.adjetId || ad.dataset.adjetTrack !== '1' ) {
				return;
			}
			var hit = e.target.closest( 'a,button,input[type="submit"],input[type="button"],input[type="image"]' );
			if ( ! hit || hit.closest( '[data-adjet-close]' ) ) {
				return;
			}
			if ( clickedBlocks[ ad.dataset.adjetId ] ) {
				return;
			}
			clickedBlocks[ ad.dataset.adjetId ] = true;
			track( ad.dataset.adjetId, 'click' );
		}, true );

		// Overlays verdrahten, AdSense-Einheiten und Countdowns anstoßen.
		overlays();
		pushAds();
		countdowns();

		// Schließen-Buttons in Overlays (ersetzen die früheren onclick-Handler).
		document.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest ? e.target.closest( '[data-adjet-close]' ) : null;
			if ( ! btn ) {
				return;
			}
			var ov = btn.closest( '[data-adjet-popup],[data-adjet-exit],.ajt-bar,.ajt-sbar' );
			if ( ! ov ) {
				// Custom code carries none of the known hooks: hide the
				// outermost element of the block's own code instead, that is
				// the direct child of the code or slot container.
				ov = btn.closest( '.adjet-ad__code > *, .adjet-ad__slot > *' );
			}
			if ( ov ) {
				ov.style.display = 'none';
				// A closed overlay stays away for the rest of the day.
				markCap( blockIdOf( btn ), 'closed' );
			}
		}, true );

		// Gutschein-Box: Klick kopiert den Code in die Zwischenablage und zeigt
		// kurz ein Häkchen. Fallback ohne Clipboard-API (http, alte Browser):
		// unsichtbares Textfeld plus execCommand('copy').
		document.addEventListener( 'click', function ( e ) {
			var btn = e.target.closest ? e.target.closest( '[data-adjet-copy]' ) : null;
			if ( ! btn ) {
				return;
			}
			var code = btn.getAttribute( 'data-adjet-copy' ) || '';
			var done = function () {
				if ( btn.dataset.adjetCopied === '1' ) {
					return; // Doppelklick: das laufende Häkchen nicht überschreiben.
				}
				btn.dataset.adjetCopied = '1';
				var old = btn.textContent;
				btn.textContent = '✓ ' + code;
				window.setTimeout( function () {
					btn.textContent = old;
					delete btn.dataset.adjetCopied;
				}, 1500 );
			};
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( code ).then( done, done );
			} else {
				var ta = document.createElement( 'textarea' );
				ta.value = code;
				ta.style.cssText = 'position:fixed;left:-9999px;top:0';
				document.body.appendChild( ta );
				ta.select();
				try { document.execCommand( 'copy' ); } catch ( err ) {}
				document.body.removeChild( ta );
				done();
			}
		}, true );

		var lazyQueue = [];

		ads.forEach( function ( ad ) {
			// Closed today stays closed today. Only overlays ever get a
			// closed key (only they have close buttons), so inline ads are
			// never hidden here.
			if ( cappedToday( ad.dataset.adjetId, 'closed' ) ) {
				ad.style.display = 'none';
				return;
			}

			var lazy    = ad.dataset.adjetLazy === '1';
			var consent = ad.dataset.adjetConsent === '1';

			if ( consent && ! consentOk ) {
				return; // Wartet auf spätere Einwilligung (siehe Listener unten).
			}

			if ( lazy ) {
				lazyQueue.push( ad );
			} else if ( consent ) {
				activate( ad ); // Consent erfüllt, nicht lazy => sofort aktivieren.
			} else {
				observeImpression( ad ); // Klassisch gerendert: zählt erst bei Sichtbarkeit.
			}
		} );

		// Lazy-Load via IntersectionObserver.
		if ( lazyQueue.length ) {
			if ( 'IntersectionObserver' in window ) {
				var io = new IntersectionObserver( function ( entries, obs ) {
					entries.forEach( function ( entry ) {
						if ( entry.isIntersecting ) {
							activate( entry.target );
							obs.unobserve( entry.target );
						}
					} );
				}, { rootMargin: '200px 0px' } );
				lazyQueue.forEach( function ( ad ) { io.observe( ad ); } );
			} else {
				lazyQueue.forEach( activate ); // Fallback ohne IO.
			}
		}

		// Falls Consent nachträglich erteilt wird: erneut prüfen.
		document.addEventListener( 'adjet:consent-updated', function () {
			if ( ! hasConsent() ) {
				return;
			}
			document.querySelectorAll( '.adjet-ad.adjet-consent' ).forEach( function ( ad ) {
				if ( ad.dataset.adjetLazy === '1' ) {
					// Wieder beobachten lassen, falls noch nicht sichtbar.
					if ( 'IntersectionObserver' in window ) {
						var io2 = new IntersectionObserver( function ( ents, o ) {
							ents.forEach( function ( en ) {
								if ( en.isIntersecting ) { activate( en.target ); o.unobserve( en.target ); }
							} );
						}, { rootMargin: '200px 0px' } );
						io2.observe( ad );
					} else {
						activate( ad );
					}
				} else {
					activate( ad );
				}
			} );
		} );
	}

	/**
	 * Rückmeldung am Opt-in-Formular anzeigen.
	 *
	 * The texts come from ADJET_CFG, translated on the server. Hard-coded
	 * English fallbacks used to sit here and were the one string a German site
	 * could never translate.
	 */
	function optinMessage( form, msg, isError ) {
		if ( ! msg ) {
			return;
		}
		if ( isError ) {
			var note = form.querySelector( '.adjet-optin-note' );
			if ( ! note ) {
				note = document.createElement( 'div' );
				note.className = 'adjet-optin-note';
				note.style.cssText = 'width:100%;margin-top:8px;font-size:13px;color:#b91c1c';
				form.appendChild( note );
			}
			note.textContent = msg;
		} else if ( form.parentNode ) {
			var done = document.createElement( 'div' );
			done.className = 'adjet-optin-done';
			done.style.cssText = 'padding:10px 0;font-weight:600;color:#0d7d6e';
			done.textContent = msg;
			form.parentNode.replaceChild( done, form );
		}
	}

	/**
	 * Newsletter-Opt-in: Formular abschicken (an die REST-Route).
	 */
	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		// Vorlagen-Formulare ohne Backend (früher onsubmit="return false").
		if ( form && form.matches && form.matches( 'form[data-adjet-noop]' ) ) {
			e.preventDefault();
			return;
		}
		if ( ! form || ! form.matches || ! form.matches( 'form[data-adjet-optin]' ) ) {
			return;
		}
		e.preventDefault();
		if ( ! CFG.restOptin ) {
			return;
		}

		var wrap    = form.closest ? form.closest( '[data-adjet-id]' ) : null;
		var blockId = wrap ? wrap.getAttribute( 'data-adjet-id' ) : '';
		var emailEl = form.querySelector( 'input[type="email"], input[name="email"]' );
		var hpEl    = form.querySelector( 'input[name="adjet_hp"]' );
		var btn     = form.querySelector( 'button, input[type="submit"]' );

		if ( btn ) { btn.disabled = true; }

		fetch( CFG.restOptin, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify( {
				block_id: blockId,
				email: emailEl ? emailEl.value : '',
				adjet_hp: hpEl ? hpEl.value : ''
			} )
		} ).then( function ( r ) {
			return r.json().catch( function () { return {}; } );
		} ).then( function ( res ) {
			if ( res && res.ok ) {
				optinMessage( form, form.getAttribute( 'data-adjet-success' ) || res.message || CFG.optinThanks, false );
			} else {
				optinMessage( form, ( res && res.message ) ? res.message : CFG.optinError, true );
				if ( btn ) { btn.disabled = false; }
			}
		} ).catch( function () {
			optinMessage( form, CFG.optinFailed, true );
			if ( btn ) { btn.disabled = false; }
		} );
	}, true );

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
} )();
