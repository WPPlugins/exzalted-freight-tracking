/**
 * Freight quote form: multi-step navigation, conditional logic, live estimate.
 * Works from the form's rendered markup, so any field/step layout supplied by the schema works.
 * The condition operators below must stay in sync with Consignly_Form::test_rule() in PHP.
 */
( function () {
	'use strict';

	function toArray( list ) {
		return Array.prototype.slice.call( list );
	}

	function init( form ) {
		var steps = toArray( form.querySelectorAll( '.consignly-step' ) );
		if ( ! steps.length ) {
			return;
		}

		var config = {};
		try {
			config = JSON.parse( form.getAttribute( 'data-consignly' ) || '{}' );
		} catch ( e ) {
			config = {};
		}

		var prev = form.querySelector( '[data-consignly-prev]' );
		var next = form.querySelector( '[data-consignly-next]' );
		var submit = form.querySelector( '[data-consignly-submit]' );
		var progress = form.querySelector( '.consignly-progress' );
		var estimateEl = form.querySelector( '.consignly-live-estimate' );
		var current = steps[ 0 ];
		var onLastStep = false;
		var estimateTimer = null;
		var estimateSeq = 0;

		form.classList.add( 'consignly-js' );
		form.noValidate = true; // We validate step by step, so hidden steps never block submission.

		// Cached pages can carry an expired security token: swap in a fresh one (falls back to the embedded one).
		var nonceField = form.querySelector( 'input[name="_wpnonce"]' );
		if ( nonceField && config.ajaxUrl && window.fetch && window.URLSearchParams ) {
			window.fetch( config.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				body: new window.URLSearchParams( { action: 'consignly_nonce' } )
			} ).then( function ( response ) {
				return response.ok ? response.json() : null;
			} ).then( function ( result ) {
				if ( result && result.success && result.data && result.data.nonce ) {
					nonceField.value = result.data.nonce;
				}
			} ).catch( function () {} );
		}

		/* ----------------------------------------------------------- Values */

		function nodesFor( key ) {
			return form.querySelectorAll( '[name="cf[' + key + ']"], [name="cf[' + key + '][]"]' );
		}

		function getValue( key ) {
			var nodes = toArray( nodesFor( key ) );
			if ( ! nodes.length ) {
				return '';
			}
			var first = nodes[ 0 ];
			if ( first.type === 'radio' ) {
				for ( var i = 0; i < nodes.length; i++ ) {
					if ( nodes[ i ].checked && ! nodes[ i ].disabled ) {
						return nodes[ i ].value;
					}
				}
				return '';
			}
			if ( first.type === 'checkbox' ) {
				if ( first.name.slice( -2 ) === '[]' ) {
					return nodes.filter( function ( n ) {
						return n.checked && ! n.disabled;
					} ).map( function ( n ) {
						return n.value;
					} );
				}
				return first.checked && ! first.disabled ? first.value : '';
			}
			return first.disabled ? '' : first.value;
		}

		/* ----------------------------------------------------- Conditional logic */

		function test( rule, val ) {
			var target = String( rule.value === null || rule.value === undefined ? '' : rule.value );
			var isArr = Array.isArray( val );
			var str = isArr ? '' : String( val );
			var numeric = ! isArr && str.trim() !== '' && target.trim() !== '' && isFinite( str ) && isFinite( target );

			switch ( rule.op ) {
				case 'is':
					if ( isArr ) {
						return val.indexOf( target ) !== -1;
					}
					return numeric ? parseFloat( str ) === parseFloat( target ) : str === target;
				case 'is_not':
					return ! test( { op: 'is', value: rule.value }, val );
				case 'contains':
					if ( isArr ) {
						return val.indexOf( target ) !== -1;
					}
					return str.toLowerCase().indexOf( target.toLowerCase() ) !== -1;
				case 'not_contains':
					return ! test( { op: 'contains', value: rule.value }, val );
				case 'gt':
					return numeric && parseFloat( str ) > parseFloat( target );
				case 'lt':
					return numeric && parseFloat( str ) < parseFloat( target );
				case 'empty':
					return isArr ? ! val.length : str.trim() === '';
				case 'not_empty':
					return isArr ? val.length > 0 : str.trim() !== '';
			}
			return false;
		}

		// Walk the fields in document order. A hidden field is disabled, so later rules see it as empty
		// (the server does the same).
		function applyConditions() {
			toArray( form.querySelectorAll( '.consignly-field' ) ).forEach( function ( wrap ) {
				var visible = true;
				var raw = wrap.getAttribute( 'data-consignly-cond' );
				if ( raw ) {
					var cond = null;
					try {
						cond = JSON.parse( raw );
					} catch ( e ) {
						cond = null;
					}
					if ( cond && cond.rules && cond.rules.length ) {
						var results = cond.rules.map( function ( rule ) {
							return test( rule, getValue( rule.field ) );
						} );
						var met = cond.relation === 'any' ? results.some( Boolean ) : results.every( Boolean );
						visible = cond.action === 'hide' ? ! met : met;
					}
				}
				wrap.hidden = ! visible;
				toArray( wrap.querySelectorAll( 'input, select, textarea' ) ).forEach( function ( el ) {
					el.disabled = ! visible;
				} );
			} );
		}

		// A required checkbox group is valid when at least one box is ticked.
		function syncGroups() {
			toArray( form.querySelectorAll( '[data-required-group]' ) ).forEach( function ( wrap ) {
				var boxes = toArray( wrap.querySelectorAll( 'input[type="checkbox"]' ) );
				var any = boxes.some( function ( b ) {
					return b.checked;
				} );
				boxes.forEach( function ( b ) {
					b.required = ! any;
				} );
			} );
		}

		/* ----------------------------------------------------------- Steps */

		function activeSteps() {
			var list = steps.filter( function ( step ) {
				return step.querySelector( '.consignly-field:not([hidden])' );
			} );
			return list.length ? list : steps;
		}

		function fieldsValid( container ) {
			var fields = toArray( container.querySelectorAll( 'input, select, textarea' ) );
			for ( var i = 0; i < fields.length; i++ ) {
				if ( ! fields[ i ].disabled && ! fields[ i ].checkValidity() ) {
					fields[ i ].reportValidity();
					return false;
				}
			}
			return true;
		}

		function refresh( moveFocus ) {
			applyConditions();
			syncGroups();

			var list = activeSteps();
			if ( list.indexOf( current ) === -1 ) {
				current = list[ 0 ];
			}
			var index = list.indexOf( current );
			onLastStep = index === list.length - 1;

			steps.forEach( function ( step ) {
				step.hidden = step !== current;
			} );
			prev.hidden = index === 0;
			next.hidden = onLastStep;
			submit.hidden = ! onLastStep;

			var legend = current.querySelector( 'legend' );
			if ( progress ) {
				var label = ( config.step || '' ) + ' ' + ( index + 1 ) + ' / ' + list.length + ( legend ? ' — ' + legend.textContent : '' );
				if ( progress.textContent !== label ) {
					progress.textContent = label; // Only touch the live region when the text really changed.
				}
			}
			if ( legend && moveFocus ) {
				legend.setAttribute( 'tabindex', '-1' );
				legend.focus();
			}

			if ( onLastStep ) {
				scheduleEstimate();
			} else if ( estimateEl ) {
				estimateEl.hidden = true;
			}
		}

		/* -------------------------------------------------------- Live estimate */

		function collect() {
			var data = {};
			toArray( form.querySelectorAll( '[name^="cf["]' ) ).forEach( function ( el ) {
				if ( el.disabled ) {
					return;
				}
				var m = el.name.match( /^cf\[([^\]]+)\](\[\])?$/ );
				if ( ! m ) {
					return;
				}
				var key = m[ 1 ];
				if ( m[ 2 ] ) {
					data[ key ] = data[ key ] || [];
					if ( el.checked ) {
						data[ key ].push( el.value );
					}
				} else if ( el.type === 'radio' || el.type === 'checkbox' ) {
					if ( el.checked ) {
						data[ key ] = el.value;
					}
				} else {
					data[ key ] = el.value;
				}
			} );
			return data;
		}

		var lastPayload = null;
		var lastText = '';

		function showEstimate( text ) {
			if ( ! estimateEl ) {
				return;
			}
			if ( text && onLastStep ) {
				estimateEl.textContent = text;
				estimateEl.hidden = false;
			} else {
				estimateEl.hidden = true;
			}
		}

		function fetchEstimate( payload ) {
			var seq = ++estimateSeq;
			window.fetch( config.restUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'omit',
				body: JSON.stringify( { fields: JSON.parse( payload ) } )
			} ).then( function ( response ) {
				return response.ok ? response.json() : null;
			} ).then( function ( result ) {
				if ( seq !== estimateSeq ) {
					return;
				}
				lastPayload = payload;
				lastText = result && result.estimate ? ( config.estimate || '' ) + ' ' + result.estimate + ( config.disclaimer ? ' — ' + config.disclaimer : '' ) : '';
				showEstimate( lastText );
			} ).catch( function () {
				showEstimate( '' );
			} );
		}

		// Only ask the server again when the answers actually changed.
		function scheduleEstimate() {
			if ( ! estimateEl || config.mode !== 'estimate' || ! config.restUrl || ! window.fetch ) {
				return;
			}
			var payload = JSON.stringify( collect() );
			window.clearTimeout( estimateTimer );
			if ( payload === lastPayload ) {
				showEstimate( lastText );
				return;
			}
			estimateTimer = window.setTimeout( function () {
				fetchEstimate( payload );
			}, 350 );
		}

		/* ----------------------------------------------------------- Events */

		next.addEventListener( 'click', function () {
			if ( ! fieldsValid( current ) ) {
				return;
			}
			var list = activeSteps();
			var index = list.indexOf( current );
			if ( index < list.length - 1 ) {
				current = list[ index + 1 ];
				refresh( true );
			}
		} );

		prev.addEventListener( 'click', function () {
			var list = activeSteps();
			var index = list.indexOf( current );
			if ( index > 0 ) {
				current = list[ index - 1 ];
				refresh( true );
			}
		} );

		form.addEventListener( 'keydown', function ( event ) {
			var tag = event.target && event.target.tagName;
			if ( event.key === 'Enter' && tag === 'INPUT' && event.target.type !== 'submit' && ! onLastStep ) {
				event.preventDefault();
				next.click();
			}
		} );

		form.addEventListener( 'input', function () {
			refresh( false );
		} );
		form.addEventListener( 'change', function () {
			refresh( false );
		} );

		form.addEventListener( 'submit', function ( event ) {
			var list = activeSteps();
			for ( var i = 0; i < list.length; i++ ) {
				// Make the step visible first so the browser can focus the invalid control.
				var wasHidden = list[ i ].hidden;
				list[ i ].hidden = false;
				if ( ! fieldsValid( list[ i ] ) ) {
					event.preventDefault();
					current = list[ i ];
					refresh( false );
					fieldsValid( current );
					return;
				}
				list[ i ].hidden = wasHidden;
			}
		} );

		refresh( false );
	}

	function boot() {
		toArray( document.querySelectorAll( '.consignly-form' ) ).forEach( init );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
