/* global pixelkeepAdmin, wp */
( function () {
	'use strict';

	const { __, _n, sprintf } = wp.i18n;
	const apiFetch = wp.apiFetch;
	const base = '/' + pixelkeepAdmin.rest;

	const post = ( path, data ) =>
		apiFetch( { path: base + path, method: 'POST', data: data || {} } );
	const get = ( path ) => apiFetch( { path: base + path } );

	const errorMessage = ( error ) =>
		( error && error.message ) ||
		__( 'Something went wrong. Please try again.', 'pixelkeep' );

	const announce = ( message ) => {
		const region = document.querySelector( '[data-pixelkeep-tool-status]' );
		if ( region ) {
			region.textContent = message;
		} else {
			// eslint-disable-next-line no-alert
			window.alert( message );
		}
	};

	const closeOnDialogButton = ( dialog ) => {
		dialog
			.querySelectorAll( '[data-dialog-close]' )
			.forEach( ( button ) =>
				button.addEventListener( 'click', () => dialog.close() )
			);
	};

	const formatDuration = ( seconds ) => {
		if ( seconds === null || seconds === undefined ) {
			return '—';
		}
		if ( seconds < 60 ) {
			return sprintf(
				/* translators: %d: Number of seconds. */
				__( '%ds', 'pixelkeep' ),
				seconds
			);
		}
		const minutes = Math.round( seconds / 60 );
		if ( minutes < 60 ) {
			return sprintf(
				/* translators: %d: Number of minutes. */
				__( '%d min', 'pixelkeep' ),
				minutes
			);
		}
		return sprintf(
			/* translators: 1: Hours, 2: Minutes. */
			__( '%1$d h %2$d min', 'pixelkeep' ),
			Math.floor( minutes / 60 ),
			minutes % 60
		);
	};

	/* ---------- Scan and tool buttons ---------- */

	const initTools = () => {
		document.querySelectorAll( '[data-pixelkeep-scan]' ).forEach( ( button ) => {
			button.addEventListener( 'click', () => {
				button.disabled = true;
				post( '/bulk/scan' )
					.then( () => window.location.reload() )
					.catch( ( error ) => {
						button.disabled = false;
						announce( errorMessage( error ) );
					} );
			} );
		} );

		const recheck = document.querySelector( '[data-pixelkeep-recheck]' );
		if ( recheck ) {
			recheck.addEventListener( 'click', () => {
				recheck.disabled = true;
				post( '/tools/recheck' )
					.then( () => window.location.reload() )
					.catch( ( error ) => {
						recheck.disabled = false;
						announce( errorMessage( error ) );
					} );
			} );
		}

		const hideSetup = document.querySelector( '[data-pixelkeep-hide-setup]' );
		if ( hideSetup ) {
			hideSetup.addEventListener( 'click', () => {
				hideSetup.disabled = true;
				post( '/tools/hide-setup' )
					.then( () => window.location.reload() )
					.catch( ( error ) => {
						hideSetup.disabled = false;
						announce( errorMessage( error ) );
					} );
			} );
		}

		const clearLogs = document.querySelector( '[data-pixelkeep-clear-logs]' );
		if ( clearLogs ) {
			clearLogs.addEventListener( 'click', () => {
				clearLogs.disabled = true;
				post( '/tools/clear-logs' )
					.then( () => window.location.reload() )
					.catch( ( error ) => {
						clearLogs.disabled = false;
						announce( errorMessage( error ) );
					} );
			} );
		}
	};

	/* ---------- Bulk page ---------- */

	const initBulk = () => {
		const root = document.querySelector( '[data-pixelkeep-bulk]' );
		if ( ! root ) {
			return;
		}

		const card = root.querySelector( '[data-pixelkeep-progress]' );
		const bar = root.querySelector( '[data-progress-bar]' );
		const summary = root.querySelector( '[data-progress-summary]' );
		const fileLine = root.querySelector( '[data-progress-file]' );
		const pause = root.querySelector( '[data-pixelkeep-pause]' );
		const resume = root.querySelector( '[data-pixelkeep-resume]' );
		const cancel = root.querySelector( '[data-pixelkeep-cancel]' );
		const failedCard = root.querySelector( '[data-pixelkeep-failed]' );
		const start = root.querySelector( '[data-pixelkeep-start]' );
		const confirm = root.querySelector( '[data-pixelkeep-confirm]' );
		const note = root.querySelector( '[data-progress-note]' );
		let timer = null;
		let lastSummary = '';
		let lastStatus = null;

		const setText = ( selector, value ) => {
			const element = root.querySelector( selector );
			if ( element ) {
				element.textContent = value;
			}
		};

		const statusText = ( progress ) => {
			switch ( progress.status ) {
				case 'running':
					return sprintf(
						/* translators: 1: Images processed, 2: Total images. */
						__( 'Processing: %1$d of %2$d images', 'pixelkeep' ),
						progress.processed,
						progress.total
					);
				case 'paused':
					return sprintf(
						/* translators: 1: Images processed, 2: Total images. */
						__( 'Paused at %1$d of %2$d images', 'pixelkeep' ),
						progress.processed,
						progress.total
					);
				case 'cancelled':
					return sprintf(
						/* translators: 1: Images processed, 2: Total images. */
						__( 'Cancelled at %1$d of %2$d images', 'pixelkeep' ),
						progress.processed,
						progress.total
					);
				case 'completed':
					return sprintf(
						/* translators: %d: Images processed. */
						_n(
							'Finished. %d image processed.',
							'Finished. %d images processed.',
							progress.processed,
							'pixelkeep'
						),
						progress.processed
					);
			}
			return '';
		};

		const render = ( progress ) => {
			if ( ! progress || progress.status === 'idle' ) {
				card.hidden = true;
				return;
			}
			card.hidden = false;
			card.dataset.state = progress.status;

			const percent = progress.total
				? Math.round( ( progress.processed / progress.total ) * 100 )
				: 100;
			bar.value = percent;

			const text = statusText( progress );
			if ( text !== lastSummary ) {
				summary.textContent = text;
				lastSummary = text;
			}

			setText( '[data-progress-done]', String( progress.done ) );
			setText( '[data-progress-skipped]', String( progress.skipped ) );
			setText( '[data-progress-failed]', String( progress.failed ) );
			setText( '[data-progress-eta]', formatDuration( progress.eta_seconds ) );
			fileLine.textContent = progress.current_file
				? sprintf(
						/* translators: %s: File name. */
						__( 'Current file: %s', 'pixelkeep' ),
						progress.current_file
				  )
				: '';

			const running = progress.status === 'running';
			const paused = progress.status === 'paused';
			pause.hidden = ! running;
			resume.hidden = ! paused;
			cancel.hidden = ! running && ! paused;
			note.hidden = ! running;

			// The library counts on this page are rendered by the server, so refresh them when a run ends.
			if ( lastStatus === 'running' && ( progress.status === 'completed' || progress.status === 'cancelled' ) ) {
				window.location.reload();
				return;
			}
			lastStatus = progress.status;

			if ( failedCard && typeof progress.failed_total === 'number' ) {
				failedCard.hidden = progress.failed_total === 0;
				setText(
					'[data-failed-summary]',
					sprintf(
						/* translators: %d: Number of images. */
						_n(
							'%d image failed.',
							'%d images failed.',
							progress.failed_total,
							'pixelkeep'
						),
						progress.failed_total
					)
				);
			}
			const restoredCard = root.querySelector( '[data-pixelkeep-restored]' );
			if ( restoredCard && typeof progress.restored_total === 'number' ) {
				restoredCard.hidden = progress.restored_total === 0;
				restoredCard.querySelector( 'button' ).disabled = running || paused;
				setText(
					'[data-restored-summary]',
					sprintf(
						/* translators: %d: Number of images. */
						_n(
							'%d image was restored and stays as it is until you optimize it again.',
							'%d images were restored and stay as they are until you optimize them again.',
							progress.restored_total,
							'pixelkeep'
						),
						progress.restored_total
					)
				);
			}
			const pendingTotal = progress[ root.dataset.pendingKey ];
			if ( start && typeof pendingTotal === 'number' ) {
				start.disabled = running || paused || pendingTotal === 0 || start.dataset.blocked === '1';
			}
		};

		const poll = () => {
			get( '/bulk/progress' )
				.then( ( progress ) => {
					render( progress );
					if ( progress.status === 'running' ) {
						timer = window.setTimeout( poll, pixelkeepAdmin.pollInterval );
					} else {
						timer = null;
					}
				} )
				.catch( () => {
					timer = window.setTimeout( poll, pixelkeepAdmin.pollInterval * 2 );
				} );
		};

		const act = ( path ) =>
			post( path )
				.then( ( progress ) => {
					render( progress );
					if ( timer === null ) {
						poll();
					}
				} )
				.catch( ( error ) => announce( errorMessage( error ) ) );

		pause.addEventListener( 'click', () => act( '/bulk/pause' ) );
		resume.addEventListener( 'click', () => act( '/bulk/resume' ) );
		cancel.addEventListener( 'click', () => act( '/bulk/cancel' ) );

		const optimizeRestored = root.querySelector( '[data-pixelkeep-optimize-restored]' );
		if ( optimizeRestored ) {
			optimizeRestored.addEventListener( 'click', () => act( '/bulk/restored' ) );
		}

		const retry = root.querySelector( '[data-pixelkeep-retry]' );
		if ( retry ) {
			retry.addEventListener( 'click', () => act( '/bulk/retry' ) );
		}

		const restoreAll = root.querySelector( '[data-pixelkeep-restore-all]' );
		if ( restoreAll ) {
			restoreAll.addEventListener( 'click', () => {
				// eslint-disable-next-line no-alert
				const confirmed = window.confirm(
					__(
						'Restore every original? Optimized files will be replaced by their backups.',
						'pixelkeep'
					)
				);
				if ( ! confirmed ) {
					return;
				}
				restoreAll.disabled = true;
				post( '/restore', { all: true } )
					.then( () => {
						restoreAll.textContent = __(
							'Restore queued. It runs in the background.',
							'pixelkeep'
						);
					} )
					.catch( ( error ) => {
						restoreAll.disabled = false;
						announce( errorMessage( error ) );
					} );
			} );
		}

		if ( confirm ) {
			closeOnDialogButton( confirm );
			const go = confirm.querySelector( '[data-confirm-go]' );
			const count = confirm.querySelector( '[data-confirm-count]' );
			const estimate = confirm.querySelector( '[data-confirm-estimate]' );

			if ( start ) {
				start.addEventListener( 'click', () => {
					go.disabled = true;
					count.textContent = '…';
					estimate.textContent = __( 'Measuring a sample…', 'pixelkeep' );
					confirm.showModal();
					post( root.dataset.estimatePath )
						.then( ( result ) => {
							count.textContent = String( result.pending );
							if ( result.sampled > 0 ) {
								estimate.textContent = sprintf(
									/* translators: 1: Estimated size, 2: Number of sampled images. */
									_n(
										'About %1$s, based on a sample of %2$d image',
										'About %1$s, based on a sample of %2$d images',
										result.sampled,
										'pixelkeep'
									),
									result.estimated_label || '0 B',
									result.sampled
								);
							} else {
								estimate.textContent = __(
									'Could not measure a sample.',
									'pixelkeep'
								);
							}
							go.disabled = result.pending === 0;
						} )
						.catch( ( error ) => {
							estimate.textContent = errorMessage( error );
						} );
				} );
			}

			go.addEventListener( 'click', () => {
				confirm.close();
				act( root.dataset.startPath );
			} );
		}

		poll();
	};

	/* ---------- Delivery test ---------- */

	const initDeliveryTest = () => {
		const button = document.querySelector( '[data-pixelkeep-delivery-test]' );
		const output = document.querySelector( '[data-delivery-test-result]' );
		if ( ! button ) {
			return;
		}
		button.addEventListener( 'click', () => {
			button.disabled = true;
			output.textContent = __( 'Testing…', 'pixelkeep' );
			post( '/delivery/test' )
				.then( ( result ) => {
					output.textContent = result.message;
				} )
				.catch( ( error ) => {
					output.textContent = errorMessage( error );
				} )
				.finally( () => {
					button.disabled = false;
				} );
		} );
	};

	/* ---------- History export ---------- */

	const initExport = () => {
		const button = document.querySelector( '[data-pixelkeep-export]' );
		if ( ! button ) {
			return;
		}
		button.addEventListener( 'click', () => {
			const params = new URLSearchParams( window.location.search );
			const query = new URLSearchParams();
			[ 'status', 'format', 's' ].forEach( ( key ) => {
				if ( params.get( key ) ) {
					query.set( key, params.get( key ) );
				}
			} );
			button.disabled = true;
			apiFetch( { path: base + '/history/export?' + query.toString(), parse: false } )
				.then( ( response ) => response.blob() )
				.then( ( blob ) => {
					const link = document.createElement( 'a' );
					link.href = URL.createObjectURL( blob );
					link.download = 'pixelkeep-history.csv';
					document.body.appendChild( link );
					link.click();
					link.remove();
					URL.revokeObjectURL( link.href );
				} )
				.catch( ( error ) => window.alert( errorMessage( error ) ) ) // eslint-disable-line no-alert
				.finally( () => {
					button.disabled = false;
				} );
		} );
	};

	/* ---------- Activity chart ---------- */

	const initChart = () => {
		const chart = document.querySelector( '[data-pixelkeep-chart]' );
		if ( ! chart ) {
			return;
		}
		const tip = chart.querySelector( '[data-chart-tip]' );
		chart.querySelectorAll( '[data-tip]' ).forEach( ( hit ) => {
			hit.addEventListener( 'mouseenter', () => {
				const box = chart.getBoundingClientRect();
				const target = hit.getBoundingClientRect();
				tip.textContent = hit.dataset.tip;
				tip.hidden = false;
				const left = target.left - box.left + target.width / 2 - tip.offsetWidth / 2 + chart.scrollLeft;
				tip.style.left = Math.max( 0, Math.min( left, chart.scrollWidth - tip.offsetWidth ) ) + 'px';
				hit.parentNode.classList.add( 'is-active' );
			} );
			hit.addEventListener( 'mouseleave', () => {
				tip.hidden = true;
				hit.parentNode.classList.remove( 'is-active' );
			} );
		} );
	};

	/* ---------- Maintenance tools ---------- */

	const initMaintenance = () => {
		const pages = ( path, onPage, after = 0 ) =>
			post( path, { after } ).then( ( page ) => {
				onPage( page );
				return page.next ? pages( path, onPage, page.next ) : page;
			} );

		const rebuild = document.querySelector( '[data-pixelkeep-rebuild]' );
		if ( rebuild ) {
			const output = document.querySelector( '[data-tool-rebuild-result]' );
			rebuild.addEventListener( 'click', () => {
				let total = 0;
				rebuild.disabled = true;
				pages( '/tools/rebuild', ( page ) => {
					total += page.rebuilt;
					output.textContent = sprintf(
						/* translators: %d: Number of images. */
						_n( 'Rebuilt %d image so far…', 'Rebuilt %d images so far…', total, 'pixelkeep' ),
						total
					);
				} )
					.then( () => {
						output.textContent = sprintf(
							/* translators: %d: Number of images. */
							_n( 'Done. Rebuilt records for %d image.', 'Done. Rebuilt records for %d images.', total, 'pixelkeep' ),
							total
						);
					} )
					.catch( ( error ) => {
						output.textContent = errorMessage( error );
					} )
					.finally( () => {
						rebuild.disabled = false;
					} );
			} );
		}

		const listInto = ( container, lines ) => {
			const list = element( 'ul', { class: 'pixelkeep-plain-list' } );
			lines.forEach( ( line ) => list.appendChild( element( 'li', {}, line ) ) );
			container.appendChild( list );
		};

		const verify = document.querySelector( '[data-pixelkeep-verify]' );
		if ( verify ) {
			const output = document.querySelector( '[data-tool-verify-result]' );
			verify.addEventListener( 'click', () => {
				let checked = 0;
				const problems = [];
				verify.disabled = true;
				output.textContent = __( 'Checking…', 'pixelkeep' );
				pages( '/tools/verify', ( page ) => {
					checked += page.checked;
					problems.push( ...page.problems );
				} )
					.then( () => {
						output.textContent = '';
						output.appendChild(
							element(
								'p',
								{},
								sprintf(
									/* translators: 1: Backups checked, 2: Problems found. */
									__( 'Checked %1$d backups. Problems found: %2$d.', 'pixelkeep' ),
									checked,
									problems.length
								)
							)
						);
						listInto(
							output,
							problems.map( ( problem ) => '#' + problem.id + ' ' + problem.title + ': ' + problem.message )
						);
					} )
					.catch( ( error ) => {
						output.textContent = errorMessage( error );
					} )
					.finally( () => {
						verify.disabled = false;
					} );
			} );
		}

		const orphans = document.querySelector( '[data-pixelkeep-orphans]' );
		if ( orphans ) {
			const output = document.querySelector( '[data-tool-orphans-result]' );
			orphans.addEventListener( 'click', () => {
				orphans.disabled = true;
				get( '/tools/orphans' )
					.then( ( result ) => {
						output.textContent = '';
						output.appendChild(
							element(
								'p',
								{},
								sprintf(
									/* translators: %d: Number of files. */
									_n( '%d orphaned backup found.', '%d orphaned backups found.', result.orphans.length, 'pixelkeep' ),
									result.orphans.length
								)
							)
						);
						if ( ! result.orphans.length ) {
							return;
						}
						listInto( output, result.orphans.map( ( orphan ) => orphan.path + ' (' + orphan.size_label + ')' ) );
						const remove = element( 'button', { type: 'button', class: 'button' }, __( 'Delete these backups', 'pixelkeep' ) );
						remove.addEventListener( 'click', () => {
							// eslint-disable-next-line no-alert
							if ( ! window.confirm( __( 'Delete these backup files for good? Images in the Media Library are not affected.', 'pixelkeep' ) ) ) {
								return;
							}
							remove.disabled = true;
							post( '/tools/orphans/delete', { confirm: true, paths: result.orphans.map( ( orphan ) => orphan.path ) } )
								.then( ( done ) => {
									output.textContent = sprintf(
										/* translators: %d: Number of files. */
										_n( 'Deleted %d backup.', 'Deleted %d backups.', done.deleted, 'pixelkeep' ),
										done.deleted
									);
								} )
								.catch( ( error ) => {
									output.textContent = errorMessage( error );
								} );
						} );
						output.appendChild( remove );
					} )
					.catch( ( error ) => {
						output.textContent = errorMessage( error );
					} )
					.finally( () => {
						orphans.disabled = false;
					} );
			} );
		}
	};

	/* ---------- Settings page ---------- */

	const initSettings = () => {
		const root = document.querySelector( '[data-pixelkeep-settings]' );
		if ( ! root ) {
			return;
		}

		const form = root.querySelector( '[data-pixelkeep-settings-form]' );
		const backup = root.querySelector( '#pixelkeep-backup' );
		const dialog = root.querySelector( '[data-pixelkeep-backup-dialog]' );
		const confirmField = root.querySelector( '[data-backup-confirm-field]' );
		const custom = root.querySelector( 'input[name$="[preset]"][value="custom"]' );

		closeOnDialogButton( dialog );

		// With network defaults in use, this site's own fields do not apply.
		const override = root.querySelector( '[data-pixelkeep-site-override]' );
		const fields = root.querySelector( '[data-pixelkeep-fields]' );
		if ( override && fields ) {
			const sync = () => {
				fields.disabled = ! override.checked;
			};
			override.addEventListener( 'change', sync );
			sync();
		}

		form.addEventListener( 'submit', ( event ) => {
			const turningOff = backup.dataset.wasOn === '1' && ! backup.checked;
			if ( turningOff && confirmField.value !== '1' ) {
				event.preventDefault();
				dialog.showModal();
			}
		} );

		dialog.querySelector( '[data-backup-confirm]' ).addEventListener( 'click', () => {
			confirmField.value = '1';
			dialog.close();
			form.requestSubmit();
		} );

		// Editing a preset-controlled value means the preset no longer describes the settings.
		[
			'jpeg_quality',
			'jpeg_lossless',
			'avif_quality',
			'webp_quality',
			'webp_lossless',
			'smart_quality',
		].forEach( ( key ) => {
			const field = root.querySelector( '#pixelkeep-' + key );
			if ( field ) {
				field.addEventListener( 'change', () => {
					custom.checked = true;
				} );
			}
		} );
	};

	/* ---------- Details modal and row actions ---------- */

	let detailsDialog = null;

	const buildDetailsDialog = () => {
		if ( detailsDialog ) {
			return detailsDialog;
		}
		detailsDialog = document.createElement( 'dialog' );
		detailsDialog.className = 'pixelkeep-dialog pixelkeep-dialog--wide pixelkeep-app';
		detailsDialog.setAttribute( 'aria-labelledby', 'pixelkeep-details-title' );
		document.body.appendChild( detailsDialog );
		detailsDialog.addEventListener( 'close', () => {
			detailsDialog.querySelectorAll( 'img[data-blob]' ).forEach( ( image ) => {
				URL.revokeObjectURL( image.src );
			} );
			detailsDialog.textContent = '';
		} );
		return detailsDialog;
	};

	const element = ( tag, attributes, text ) => {
		const node = document.createElement( tag );
		Object.entries( attributes || {} ).forEach( ( [ name, value ] ) => {
			node.setAttribute( name, value );
		} );
		if ( text !== undefined ) {
			node.textContent = text;
		}
		return node;
	};

	const renderCompare = ( container, item ) => {
		const compare = element( 'div', { class: 'pixelkeep-compare' } );
		const after = element( 'img', { alt: __( 'Optimized image', 'pixelkeep' ), src: item.current_url } );
		const before = element( 'img', {
			alt: __( 'Original image', 'pixelkeep' ),
			class: 'pixelkeep-compare__before',
			'data-blob': '1',
		} );
		compare.appendChild( after );
		compare.appendChild( before );
		compare.appendChild( element( 'div', { class: 'pixelkeep-compare__divider' } ) );
		compare.appendChild(
			element( 'span', { class: 'pixelkeep-compare__label pixelkeep-compare__label--before' }, __( 'Original', 'pixelkeep' ) )
		);
		compare.appendChild(
			element( 'span', { class: 'pixelkeep-compare__label pixelkeep-compare__label--after' }, __( 'Optimized', 'pixelkeep' ) )
		);

		const range = element( 'input', {
			type: 'range',
			min: '0',
			max: '100',
			value: '50',
			class: 'pixelkeep-compare-range',
			'aria-label': __( 'Compare original and optimized', 'pixelkeep' ),
		} );
		range.addEventListener( 'input', () => {
			compare.style.setProperty( '--pf-compare-position', range.value + '%' );
		} );

		after.addEventListener( 'load', () => {
			if ( after.naturalWidth && after.naturalHeight ) {
				compare.style.setProperty(
					'--pf-compare-ratio',
					after.naturalWidth + ' / ' + after.naturalHeight
				);
			}
		} );

		container.appendChild( compare );
		container.appendChild( range );

		apiFetch( { path: base + '/items/' + item.id + '/original', parse: false } )
			.then( ( response ) => response.blob() )
			.then( ( blob ) => {
				before.src = URL.createObjectURL( blob );
			} )
			.catch( () => {
				compare.remove();
				range.remove();
			} );
	};

	const renderFilesTable = ( container, item ) => {
		const wrapper = element( 'div', { class: 'pixelkeep-table-scroll' } );
		const table = element( 'table', { class: 'widefat striped' } );
		const head = element( 'thead' );
		const headRow = element( 'tr' );
		[
			__( 'Size', 'pixelkeep' ),
			__( 'Format', 'pixelkeep' ),
			__( 'Dimensions', 'pixelkeep' ),
			__( 'Before', 'pixelkeep' ),
			__( 'After', 'pixelkeep' ),
			__( 'Saved', 'pixelkeep' ),
			__( 'Method', 'pixelkeep' ),
			__( 'Quality', 'pixelkeep' ),
			__( 'Date', 'pixelkeep' ),
		].forEach( ( label ) => {
			headRow.appendChild( element( 'th', { scope: 'col' }, label ) );
		} );
		head.appendChild( headRow );
		table.appendChild( head );

		const body = element( 'tbody' );
		item.files.forEach( ( file ) => {
			const row = element( 'tr' );
			[
				file.size_name,
				file.format.toUpperCase(),
				file.width + '×' + file.height,
				file.before_label || '0 B',
				file.after_label || '0 B',
				file.saved_pct + '%',
				file.method || '—',
				file.quality_label || '—',
				file.updated_at,
			].forEach( ( value ) => row.appendChild( element( 'td', {}, value ) ) );
			body.appendChild( row );
		} );
		table.appendChild( body );
		wrapper.appendChild( table );
		container.appendChild( wrapper );
	};

	const openDetails = ( id ) => {
		const dialog = buildDetailsDialog();
		dialog.textContent = '';
		dialog.appendChild(
			element( 'h2', { id: 'pixelkeep-details-title' }, __( 'Loading…', 'pixelkeep' ) )
		);
		if ( ! dialog.open ) {
			dialog.showModal();
		}

		get( '/items/' + id )
			.then( ( item ) => {
				dialog.textContent = '';
				const title = element( 'h2', { id: 'pixelkeep-details-title', tabindex: '-1' }, item.title );
				dialog.appendChild( title );

				if ( item.message ) {
					dialog.appendChild( element( 'p', {}, item.message ) );
				}
				if ( item.has_backup && item.current_url ) {
					renderCompare( dialog, item );
				}
				if ( item.files.length ) {
					renderFilesTable( dialog, item );
				} else {
					dialog.appendChild(
						element( 'p', { class: 'pixelkeep-muted' }, __( 'This image has not been processed yet.', 'pixelkeep' ) )
					);
				}

				const actions = element( 'p', { class: 'pixelkeep-actions' } );
				const close = element( 'button', { type: 'button', class: 'button' }, __( 'Close', 'pixelkeep' ) );
				close.addEventListener( 'click', () => dialog.close() );
				actions.appendChild( close );
				dialog.appendChild( actions );
				// Focusing the Close button would scroll a long list of sizes to its end.
				title.focus();
			} )
			.catch( ( error ) => {
				dialog.textContent = '';
				dialog.appendChild( element( 'h2', { id: 'pixelkeep-details-title' }, errorMessage( error ) ) );
				const close = element( 'button', { type: 'button', class: 'button' }, __( 'Close', 'pixelkeep' ) );
				close.addEventListener( 'click', () => dialog.close() );
				dialog.appendChild( close );
			} );
	};

	const runAction = ( button ) => {
		const id = button.dataset.pixelkeepId;
		const action = button.dataset.pixelkeepAction;

		if ( action === 'details' ) {
			openDetails( id );
			return;
		}

		if ( action === 'restore' ) {
			// eslint-disable-next-line no-alert
			const confirmed = window.confirm(
				__( 'Restore the original of this image?', 'pixelkeep' )
			);
			if ( ! confirmed ) {
				return;
			}
		}

		const path = '/items/' + id + '/' + ( action === 'restore' ? 'restore' : 'optimize' );
		const label = button.textContent;
		button.disabled = true;
		button.textContent = __( 'Working…', 'pixelkeep' );

		post( path, { force: action === 'reoptimize' } )
			.then( ( item ) => {
				const result = item.result || {};
				if ( result.message ) {
					button.textContent = label;
					button.disabled = false;
					// eslint-disable-next-line no-alert
					window.alert( result.message );
					return;
				}
				window.location.reload();
			} )
			.catch( ( error ) => {
				button.textContent = label;
				button.disabled = false;
				// eslint-disable-next-line no-alert
				window.alert( errorMessage( error ) );
			} );
	};

	const initActions = () => {
		// Delegated, because the attachment modal adds its fields after page load.
		document.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( '.pixelkeep-action' );
			if ( button ) {
				event.preventDefault();
				runAction( button );
			}
		} );
	};

	document.addEventListener( 'DOMContentLoaded', () => {
		initTools();
		initBulk();
		initDeliveryTest();
		initExport();
		initChart();
		initMaintenance();
		initSettings();
		initActions();
	} );
} )();
