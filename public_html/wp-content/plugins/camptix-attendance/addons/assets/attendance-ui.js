var camptix = camptix || {};

jQuery(document).ready(function($){

	camptix.models = camptix.models || {};
	camptix.views = camptix.views || {};
	camptix.collections = camptix.collections || {};

	/**
	 * Attendee Model
	 *
	 * This model represents an attendee and their attendance status.
	 */
	camptix.models.Attendee = Backbone.Model.extend({
		defaults: function() {
			return {
				id: null,
				status: false,
				sort: 'firstName',
				avatar: '',
				firstName: '',
				lastName: '',
				extras: []
			}
		},

		/**
		 * Set the attendance status and save on server.
		 */
		toggle: function( attended, options ) {
			return this.save( { status: attended }, options );
		},

		/**
		 * Sync attendance status with the server.
		 */
		sync: function( method, model, options ) {
			var model = this;
			model.trigger( 'camptix:sync:start' );

			options = options || {};
			options.context = this;
			options.type = 'GET';

			options.data = _.extend( options.data || {}, {
				action: 'camptix-attendance',
				camptix_secret: _camptixAttendanceSecret
			});

			if ( method == 'read' ) {
				options.data = _.extend( options.data || {}, {
					camptix_action: 'sync-model',
					camptix_id: this.id
				});

				return wp.ajax.send( options ).always( function() { model.trigger( 'camptix:sync:end' ); } );

			} else if ( method == 'update' ) {
				options.data = _.extend( options.data || {}, {
					camptix_action: 'sync-model',
					camptix_set_attendance: this.get( 'status' ),
					camptix_id: this.id
				});

				return wp.ajax.send( options ).always( function() { model.trigger( 'camptix:sync:end' ); } );
			}
		}
	});

	/**
	 * Attendees Collection
	 *
	 * A collection to query and hold lists of attendees.
	 */
	camptix.collections.AttendeesList = Backbone.Collection.extend({

		model: camptix.models.Attendee,

		initialize: function( models, options ) {
			this._hasMore = true;
			this.query = options.query;
			this.controller = options.controller;
		},

		/**
		 * Talk to the server for more items.
		 */
		sync: function( method, model, options ) {
			if ( method == 'read' ) {
				options = options || {};
				options.context = this;
				options.type = 'GET';
				options.data = _.extend( options.data || {}, {
					action: 'camptix-attendance',

					camptix_action: 'sync-list',
					camptix_paged: Math.floor( this.length / 50 ) + 1,
					camptix_secret: _camptixAttendanceSecret
				});

				if ( this.query.search )
					options.data.camptix_search = this.query.search;

				if ( this.query.filters )
					options.data.camptix_filters = this.query.filters;

				return wp.ajax.send( options );
			}
		},

		/**
		 * Returns true if this collection (potentially) has more items.
		 */
		hasMore: function() {
			return this._hasMore;
		},

		/**
		 * Get more items with this query.
		 */
		more: function( options ) {
			var that = this;

			if ( ! this.hasMore() ) {
				return $.Deferred().resolveWith( this ).promise();
			}

			if ( this._more && 'pending' === this._more.state() ) {
				return this._more;
			}

			return this._more = this.fetch({ remove: false }).done( function( resp ) {
				if ( _.isEmpty( resp ) || resp.length < 50 ) {
					that._hasMore = false;
					this.controller.trigger( 'more:toggle', this._hasMore );
				}
			});
		}
	});

	/**
	 * Attendee View
	 *
	 * A view of a single attendee in a list.
	 */
	camptix.views.AttendeeView = Backbone.View.extend({
		tagName: 'li',
		className: 'item',

		template: wp.template( 'attendee' ),

		events: {
			'fastClick': 'toggle'
		},

		initialize: function( options ) {
			this.controller = options.controller;

			this.listenTo( this.model, 'change', this.render );
			this.listenTo( this.model, 'destroy', this.remove );
			this.listenTo( this.model, 'camptix:sync:start', this.syncStart );
			this.listenTo( this.model, 'camptix:sync:end', this.syncEnd );
		},

		/**
		 * Render the attendee list item.
		 */
		render: function() {
			var attendeeData = _.extend( this.model.toJSON(), { sort: this.controller.filterSettings.sort } );
			this.$el.html( this.template( attendeeData ) );

			// The list's swipe handler finds the attendee through the row.
			this.$el.data( 'model', this.model );
			return this;
		},

		/**
		 * Show a spinner.
		 */
		syncStart: function() {
			this.$el.addClass( 'camptix-loading' );
		},

		/**
		 * Hide the spinner.
		 */
		syncEnd: function() {
			this.$el.removeClass( 'camptix-loading' );
		},

		/**
		 * Open the Attendee Toggle modal.
		 */
		toggle: function() {
			// This touch was to stop a scroll.
			if ( +new Date() - this.controller.lastScroll < 200 )
				return;

			// This click ended a swipe, which already did its job.
			if ( +new Date() < this.controller.suppressClickUntil )
				return;

			var toggleView = new camptix.views.AttendeeToggleView({ model: this.model, controller: this.controller });
			$(document.body).append( toggleView.render().el );
		}
	});

	/**
	 * Attendee Toggle View
	 *
	 * The modal that pops up when an attendee is selected
	 * from the list. Here you can toggle their status.
	 */
	camptix.views.AttendeeToggleView = Backbone.View.extend({
		className: 'attendee-toggle-wrap',

		template: wp.template( 'attendee-toggle' ),

		events: {
			'fastClick .yes': 'yes',
			'fastClick .no': 'no',
			'fastClick .close': 'close'
		},

		initialize: function( options ) {
			this.controller = options.controller;
			this.$overlay = $('.overlay');
		},

		/**
		 * Render modal.
		 */
		render: function() {
			this.$el.html( this.template( _.extend( this.model.toJSON(), { eventName: _camptixAttendanceEventName } ) ) );
			this.$overlay.show();
			return this;
		},

		/**
		 * Set to attending.
		 */
		yes: function() {
			this.controller.trigger( 'flush' );
			this.model.toggle( true );
			return this.close();
		},

		/**
		 * Set to not attending.
		 */
		no: function() {
			this.controller.trigger( 'flush' );
			this.model.toggle( false );
			return this.close();
		},

		/**
		 * Close modal without changing any settings.
		 */
		close: function() {
			this.$overlay.hide();
			this.remove();
			this.trigger( 'closed' );
			return false;
		}
	});

	/**
	 * Search View
	 *
	 * A search view invoked via Menu - Search.
	 */
	camptix.views.AttendeeSearchView = Backbone.View.extend({
		className: 'attendee-search-view',
		template: wp.template( 'attendee-search' ),

		events: {
			'input input':  'search',
			'keyup input':  'search',
			'change input': 'search',
			'search input': 'search',
			'fastClick .close': 'close'
		},

		initialize: function( options ) {
			if ( options && options.controller ) {
				this.controller = options.controller;
			}
		},

		/**
		 * Render Search view.
		 */
		render: function() {
			this.$el.html( this.template() );
			return this;
		},

		/**
		 * Ask the controller to perform a new search.
		 */
		search: function( event ) {
			if ( event.keyCode == 13 ) {
				this.$el.find( 'input' ).blur();
			}

			var keyword = event.target.value || '';
			this.controller.trigger( 'search', keyword );
		},

		/**
		 * Close the view and reset search.
		 */
		close: function() {
			this.controller.trigger( 'search', '' );
			this.remove();
		}
	});

	/**
	 * Filter View
	 *
	 * Invoked via Menu - Filters.
	 */
	camptix.views.AttendeeFilterView = Backbone.View.extend({
		className: 'attendee-filter-view',
		template: wp.template( 'attendee-filter' ),

		events: {
			'fastClick .close': 'close',
			'fastClick .filter-sort li': 'toggleSort',
			'fastClick .filter-attendance li': 'toggleAttendance',
			'fastClick .filter-tickets li': 'toggleTickets',
			'fastClick .filter-bulk li': 'bulkAction'
		},

		initialize: function( options ) {
			this.controller = options.controller;
			this.filterSettings = options.filterSettings || {};
		},

		/**
		 * Render the filters menu.
		 */
		render: function() {
			this.$el.html( this.template( _.extend( { ticketTitles: _camptixAttendanceTicketTitles }, this.filterSettings ) ) );
			return this;
		},

		/**
		 * Close the filter screen.
		 */
		close: function() {
			this.remove();
		},

		/**
		 * Toggle items in the attendance status list.
		 */
		toggleAttendance: function( event ) {
			var selection = $( event.target ).data( 'attendance' );
			this.filterSettings.attendance = selection;
			this.render();

			this.controller.trigger( 'filter', this.filterSettings );
		},

		/**
		 * Toggle items in the tickets list.
		 */
		toggleTickets: function( event ) {
			var ticket_id = $( event.target ).data( 'ticket-id' );

			// Remove or append the ticket_id to the filter settings.
			if ( _.contains( this.filterSettings.tickets, ticket_id ) ) {
				this.filterSettings.tickets = _.without( this.filterSettings.tickets, ticket_id );
			} else {
				this.filterSettings.tickets.push( ticket_id );
			}

			this.render();
			this.controller.trigger( 'filter', this.filterSettings );
		},

		/**
		 * Toggle sort order for tickets list
		 */
		toggleSort: function( event ) {
			var sortOrder = $( event.target ).data( 'sort' );
			this.filterSettings.sort = sortOrder;
			this.render();

			this.controller.trigger( 'filter', this.filterSettings );
		},

		/**
		 * Start a bulk attendance action on everything matching the current filters.
		 */
		bulkAction: function( event ) {
			var attending = 'true' === String( $( event.target ).data( 'attending' ) );

			this.controller.trigger( 'bulk', attending );
			this.close();
		}
	});

	/**
	 * Bulk Confirm View
	 *
	 * The modal that confirms a bulk attendance change, showing the live count
	 * of matching attendees before anything is written.
	 */
	camptix.views.BulkConfirmView = Backbone.View.extend({
		className: 'attendee-toggle-wrap',

		template: wp.template( 'attendee-bulk-confirm' ),

		events: {
			'fastClick .yes': 'yes',
			'fastClick .no': 'close',
			'fastClick .close': 'close'
		},

		initialize: function( options ) {
			this.controller = options.controller;
			this.count = options.count;
			this.attending = options.attending;
			this.error = options.error || false;
			this.$overlay = $('.overlay');
		},

		render: function() {
			this.$el.html( this.template({
				count: this.count,
				attending: this.attending,
				error: this.error
			}) );
			this.$overlay.show();
			return this;
		},

		/**
		 * Confirmed: apply the bulk change, guarded by the previewed count.
		 */
		yes: function() {
			var view = this;

			wp.ajax.send({
				type: 'POST',
				data: {
					action: 'camptix-attendance',
					camptix_secret: _camptixAttendanceSecret,
					camptix_action: 'sync-bulk',
					camptix_bulk_nonce: _camptixAttendanceBulkNonce,
					camptix_set_attendance: this.attending ? 'true' : 'false',
					camptix_expected_count: this.count,
					camptix_filters: this.controller.filterSettings,
					camptix_search: this.controller.keyword || ''
				}
			}).done( function() {
				view.close();
				view.controller.refresh();
			}).fail( function( response ) {
				view.error = response && response.error ? response.error : 'not_allowed';
				view.count = response && response.actual ? response.actual : view.count;
				view.render();
			});

			return false;
		},

		close: function() {
			this.$overlay.hide();
			this.remove();
			return false;
		}
	});

	/**
	 * Undo Bar View
	 *
	 * Says what a swipe just did, with a button to undo it, for 4 seconds.
	 */
	camptix.views.UndoBarView = Backbone.View.extend({
		className: 'attendee-undo-bar',

		attributes: {
			role: 'status'
		},

		template: wp.template( 'attendee-undo' ),

		events: {
			'click .attendee-undo-button': 'undo'
		},

		initialize: function( options ) {
			this.controller = options.controller;
			this.attended = options.attended;
			this.name = options.name;
			this.kind = options.kind;
			this.canUndo = false !== options.canUndo;
			this.closed = false;
		},

		render: function() {
			this.$el.html( this.template( { name: this.name, kind: this.kind, canUndo: this.canUndo } ) );
			this.timer = setTimeout( _.bind( this.close, this ), 4000 );
			return this;
		},

		/**
		 * Reverse the swipe, once.
		 */
		undo: function() {
			if ( this.closed ) {
				return false;
			}

			var current = this.controller.collection && this.controller.collection.get( this.model.id ),
				target = current || this.model;

			this.close();

			// After a search or Refresh the row on screen has a new model. Undo through
			// it, starting from the swiped status, and keep the old one in step.
			if ( target !== this.model ) {
				target.set( 'status', this.attended );
				this.model.set( 'status', ! this.attended );
			}

			this.controller.swipeAttendee( target, ! this.attended, { silent: true } );
			return false;
		},

		close: function() {
			clearTimeout( this.timer );
			this.closed = true;
			this.remove();
		}
	});

	/**
	 * Main Application View and controller.
	 */
	camptix.views.Application = Backbone.View.extend({
		template: wp.template( 'application' ),

		/**
		 * Main Application events/controls.
		 */
		events: {
			'fastClick .dashicons-menu': 'menu',
			'fastClick .submenu .search': 'searchView',
			'fastClick header h1': 'searchView',
			'fastClick .submenu .sort': 'sortView',
			'fastClick .submenu .refresh': 'refresh',
			'fastClick .submenu .qr': 'qr',
			'fastClick .submenu .filter': 'filterView'
		},

		/**
		 * Initialize the application.
		 */
		initialize: function() {
			this.cache = [];
			this.query = {};
			this.requests = [];
			this.lastScroll = 0;

			this.filterSettings = {
				'attendance': 'none',
				'tickets': _camptixAttendanceTickets,
				'search': '',
				'sort': 'firstName'
			};

			this.render();

			this.$header = this.$el.find( 'header' );
			this.$menu = this.$header.find( '.menu' );

			this.scroll = _.chain( this.scroll ).bind( this ).value();
			this.$list = this.$el.find( '.attendees-list' );
			this.$list.on( 'scroll', this.scroll );
			this.setupSwipe();
			this.$loading = this.$list.find( '.loading' );

			this.on( 'search', _.debounce( this.search, 350 ), this );
			this.on( 'flush', this.flush, this );
			this.on( 'more:toggle', this.moreToggle, this );
			this.on( 'filter', this.filter, this );
			this.on( 'bulk', this.bulkMark, this );

			this.setupCollection();

			if ( window._camptixAttendanceQRScanning ) {
				this.qr();
			}
		},

		/**
		 * Runs when hasMore is toggled in the current collection.
		 */
		moreToggle: function( hasMore ) {
			this.$loading.toggle( hasMore );
		},

		/**
		 * Setup a collection (or retrieve one from cache)
		 */
		setupCollection: function( query ) {
			var collection,
				options = {};

			// Dispose of the current collection and cache it for later use.
			if ( 'undefined' !== typeof this.collection ) {
				this.collection.off( null, null, this );
				this.cache.push( this.collection );
			}

			query = _.defaults( query || {}, {
				search: '',
				filters: _.clone( this.filterSettings )
			});

			options.query = query;
			options.controller = this;

			collection = _.find( this.cache, function( collection ) {
				return _.isEqual( collection.query, options.query );
			} );

			if ( ! collection ) {
				collection = new camptix.collections.AttendeesList( [], options );
			}

			this.query = query;
			this.collection = collection;
			this.collection.on( 'add', this.add, this );
			this.collection.on( 'reset', this.reset, this );

			// Clear the list before adding things back.
			this.$list.find( 'li.item' ).remove();

			if ( this.collection.length ) {
				this.collection.trigger( 'reset' );
			} else {
				this.collection.more().done( this.scroll );
			}

			this.trigger( 'more:toggle', collection.hasMore() );
		},

		/**
		 * Scroll event handler.
		 */
		scroll: function() {
			var view = this,
				el = this.$list[0];

			this.lastScroll = +new Date();

			if ( ! this.collection.hasMore() )
				return;

			if ( el.scrollHeight < el.scrollTop + ( el.clientHeight * 3 ) ) {
				this.collection.more().done(function() {
					view.scroll();
				});
			}
		},

		/**
		 * Render the application view.
		 */
		render: function() {
			this.$el.html( this.template( { eventName: _camptixAttendanceEventName } ) );
			$(document.body).append( this.el );
			return this;
		},

		/**
		 * Append a single AttendeeView item (from a model) to the list.
		 */
		add: function( item ) {
			var view = new camptix.views.AttendeeView({ model: item, controller: this });
			this.$loading.before( view.render().el );
		},

		/**
		 * A collection is reset. Make sure everything is added back to the view.
		 */
		reset: function() {
			this.collection.each( this.add, this );
		},

		/**
		 * Toggle nav menu.
		 */
		menu: function( event ) {
			this.$menu.toggleClass( 'dropdown' );
		},

		/**
		 * Show the Search view.
		 */
		searchView: function() {
			this.$menu.removeClass( 'dropdown' );
			this.searchView = new camptix.views.AttendeeSearchView({ controller: this });
			this.$header.append( this.searchView.render().el );

			this.searchView.$el.find('input').focus();
			return false;
		},

		/**
		 * Show the Filter Settings view.
		 */
		filterView: function() {
			this.$menu.removeClass( 'dropdown' );
			this.filterView = new camptix.views.AttendeeFilterView({ controller: this, filterSettings: this.filterSettings });
			this.$el.append( this.filterView.render().el );
			return false;
		},

		/**
		 * Let volunteers swipe a row: right to check someone in, left to undo it.
		 *
		 * One set of handlers on the list covers every row, including rows added
		 * while scrolling or re-rendered after a change. Rows only allow vertical
		 * panning (touch-action), so a mostly vertical drag stays a scroll.
		 */
		setupSwipe: function() {
			var app = this;

			this.swipe = null;
			this.suppressClickUntil = 0;

			this.$list.on( 'pointerdown', 'li.item', function( event ) {
				var e = event.originalEvent;

				if ( 'mouse' === e.pointerType && 0 !== e.button ) {
					return;
				}

				// One drag at a time. A new first finger means the last drag's end got lost.
				if ( app.swipe ) {
					if ( ! e.isPrimary ) {
						return;
					}

					app.cancelSwipe();
				}

				app.swipe = {
					$row: $( this ),
					model: $( this ).data( 'model' ),
					startX: e.clientX,
					startY: e.clientY,
					dx: 0,
					decided: null,
					pointerId: e.pointerId
				};
			} );

			// On the document, so a drag that ends outside the list (or after its row
			// was re-rendered) still ends.
			$( document ).on( 'pointermove', function( event ) {
				app.swipeMove( event.originalEvent );
			} );

			$( document ).on( 'pointerup', function( event ) {
				app.swipeEnd( event.originalEvent, false );
			} );

			$( document ).on( 'pointercancel', function( event ) {
				app.swipeEnd( event.originalEvent, true );
			} );
		},

		/**
		 * Drop the current drag without acting on it.
		 */
		cancelSwipe: function() {
			if ( this.swipe ) {
				this.swipe.$row.removeClass( 'swiping swipe-right swipe-left' ).css( 'transform', '' );
				this.swipe = null;
			}
		},

		/**
		 * Move the row with the finger, once the drag is clearly sideways.
		 */
		swipeMove: function( e ) {
			var swipe = this.swipe, dx, dy;

			if ( ! swipe || e.pointerId !== swipe.pointerId ) {
				return;
			}

			// The mouse button was let go somewhere we didn't hear about.
			if ( 'mouse' === e.pointerType && 0 === e.buttons ) {
				this.cancelSwipe();
				return;
			}

			dx = e.clientX - swipe.startX;
			dy = e.clientY - swipe.startY;

			if ( ! swipe.decided ) {
				if ( Math.abs( dx ) < 10 && Math.abs( dy ) < 10 ) {
					return;
				}

				// Anything that isn't clearly sideways is a scroll.
				if ( Math.abs( dx ) <= 2 * Math.abs( dy ) ) {
					this.swipe = null;
					return;
				}

				swipe.decided = 'swipe';
				swipe.$row.addClass( 'swiping' );

				// Close the keyboard (after a search), so it doesn't cover the undo bar.
				if ( document.activeElement && $( document.activeElement ).is( 'input, textarea' ) ) {
					document.activeElement.blur();
				}

				try {
					swipe.$row[0].setPointerCapture( e.pointerId );
				} catch ( error ) {
					// Not all browsers allow capture here; the list still gets the events.
				}
			}

			swipe.dx = dx;
			swipe.$row
				.css( 'transform', 'translateX(' + dx + 'px)' )
				.toggleClass( 'swipe-right', dx > 0 )
				.toggleClass( 'swipe-left', dx < 0 );
		},

		/**
		 * Finish a drag: act on a long enough swipe, then put the row back.
		 */
		swipeEnd: function( e, cancelled ) {
			var swipe = this.swipe;

			if ( ! swipe || e.pointerId !== swipe.pointerId ) {
				return;
			}

			this.swipe = null;

			if ( 'swipe' === swipe.decided ) {
				this.suppressClickUntil = +new Date() + 400;

				if ( ! cancelled && swipe.model && Math.abs( swipe.dx ) >= 0.4 * swipe.$row.outerWidth() ) {
					this.swipeAttendee( swipe.model, swipe.dx > 0 );
				}
			}

			swipe.$row.removeClass( 'swiping swipe-right swipe-left' ).css( 'transform', '' );
		},

		/**
		 * Check an attendee in, or undo it, after a swipe.
		 */
		swipeAttendee: function( model, attended, options ) {
			var app = this,
				name = model.get( 'firstName' ) + ' ' + model.get( 'lastName' ),
				previous = model.pendingSave,
				done = $.Deferred(),
				save;

			if ( !! model.get( 'status' ) === attended ) {
				return;
			}

			this.trigger( 'flush' );
			this.adjustCount( attended ? 1 : -1 );

			// Show the new status now, but send it only after any earlier save for this
			// attendee has finished, so a quick Undo can't reach the server first.
			model.set( 'status', attended );
			model.pendingSave = done.promise();

			save = function() {
				var request = model.toggle( attended, {
					error: function() {
						// Put it back, unless a newer swipe has changed it since.
						if ( !! model.get( 'status' ) === attended ) {
							model.set( 'status', ! attended );
							app.adjustCount( attended ? -1 : 1 );
						}

						app.showUndoBar( { model: model, attended: attended, name: name, kind: 'error', canUndo: false } );
					}
				} );

				$.when( request ).always( function() {
					done.resolve();
				} );
			};

			if ( previous ) {
				previous.always( save );
			} else {
				save();
			}

			if ( navigator.vibrate ) {
				try {
					navigator.vibrate( 30 );
				} catch ( error ) {
					// Some browsers block vibration until the page has been tapped.
				}
			}

			window._camptixAttendanceSounds.beep();

			// The undo itself doesn't get its own undo bar.
			if ( ! ( options && options.silent ) ) {
				this.showUndoBar( {
					model: model,
					attended: attended,
					name: name,
					kind: attended ? 'in' : 'out'
				} );
			}
		},

		/**
		 * Update the header count, when this version of the page has one.
		 */
		adjustCount: function( delta ) {
			if ( _.isFunction( this.adjustStats ) ) {
				this.adjustStats( delta );
			}
		},

		/**
		 * Show the bar along the bottom, replacing any that is still showing.
		 */
		showUndoBar: function( options ) {
			if ( this.undoBar ) {
				this.undoBar.close();
			}

			this.undoBar = new camptix.views.UndoBarView( _.extend( { controller: this }, options ) );
			$( document.body ).append( this.undoBar.render().el );
		},

		/**
		 * Remove everything from the list, flush all caches
		 * and setup a new collection with the current settings.
		 */
		refresh: function() {
			this.$menu.removeClass( 'dropdown' );
			delete this.collection;
			this.flush();
			this.setupCollection();
			return false;
		},

		/**
		 * Show or hide the QR code scanner.
		 *
		 * A scan looks up the attendee and opens the same toggle as tapping them in
		 * the list, so the volunteer still confirms who is checking in.
		 */
		qr: function() {
			var that = this,
				active = this.$el.toggleClass( 'qr-scanner-active' ).hasClass( 'qr-scanner-active' );

			this.$menu.removeClass( 'dropdown' );

			if ( ! this.scanner ) {
				this.$qrMessage = this.$el.find( '.qr-scanner-message' );
				this.lastScan = null;

				// On touch devices, jquery.fastbutton handles taps anywhere in the app and then cancels the
				// click that follows. The scanner's own buttons only listen for that click, so keep its taps away.
				this.$el.find( '.qr-scanner-wrap' ).on( 'touchstart', function( event ) {
					event.stopPropagation();
				} );

				this.scanner = new Html5QrcodeScanner( 'qr-scanner', { fps: 10, qrbox: this.qrbox }, false );
				this.scanner.render( function( decodedText ) {
					that.onScan( decodedText );
				} );
				return false;
			}

			if ( active ) {
				this.scanner.resume();
			} else {
				this.scanner.pause( true );
			}

			return false;
		},

		/**
		 * Square scanning box, 90% of the smaller side of the viewfinder.
		 */
		qrbox: function( width, height ) {
			var side = Math.max( Math.min( width, height ) * 0.9, 50 );

			return { width: side, height: side };
		},

		/**
		 * Look up a scanned code.
		 *
		 * @param {string} decodedText
		 */
		onScan: function( decodedText ) {
			var that = this;

			// The camera reads the same code many times a second while it's held up.
			if ( this.lastScan === decodedText ) {
				return;
			}

			this.lastScan = decodedText;
			this.scanner.pause( true );
			this.showScanMessage( '' );

			wp.ajax.send( {
				type: 'GET',
				data: {
					action: 'camptix-attendance',
					camptix_secret: _camptixAttendanceSecret,
					qrcode: decodedText
				}
			} ).done( function( attendees ) {
				// Use the attendee from the list when it's there, so their row updates once they're checked in.
				var model = that.collection.get( attendees[0].id ),
					toggleView;

				if ( model ) {
					model.set( attendees[0] );
				} else {
					model = new camptix.models.Attendee( attendees[0] );
				}

				toggleView = new camptix.views.AttendeeToggleView( {
					model: model,
					controller: that
				} );

				window._camptixAttendanceSounds.beep();
				$( document.body ).append( toggleView.render().el );

				// Scan the next person once the volunteer has dealt with this one.
				toggleView.once( 'closed', function() {
					that.lastScan = null;
					that.scanner.resume();
				} );
			} ).fail( function( message ) {
				window._camptixAttendanceSounds.blm();
				that.showScanMessage( 'string' === typeof message ? message : 'Something went wrong. Please try again.', true );

				// Allow the same code again after a moment, e.g. once it has been fixed.
				setTimeout( function() {
					that.lastScan = null;
					that.scanner.resume();
				}, 3000 );
			} );
		},

		/**
		 * Show the result of a scan under the scanner.
		 *
		 * @param {string}  message
		 * @param {boolean} isError
		 */
		showScanMessage: function( message, isError ) {
			this.$qrMessage.text( message ).toggleClass( 'is-error', !! isError );
		},

		/**
		 * Re-initialize a calloction with a search term.
		 */
		search: function( keyword ) {
			this.keyword = this.keyword || '';
			if ( keyword == this.keyword )
				return;

			this.keyword = keyword;
			this.setupCollection({ search: this.keyword });
		},

		/**
		 * Re-initialize a collection with (possibly) new filter settings.
		 */
		filter: function( settings ) {
			this.filterSettings = settings;
			delete this.collection;
			this.flush();
			this.setupCollection();
		},

		/**
		 * Preview a bulk attendance change (dry run), then open the confirm modal.
		 */
		bulkMark: function( attending ) {
			var controller = this;

			wp.ajax.send({
				type: 'POST',
				data: {
					action: 'camptix-attendance',
					camptix_secret: _camptixAttendanceSecret,
					camptix_action: 'sync-bulk',
					camptix_bulk_nonce: _camptixAttendanceBulkNonce,
					camptix_dry_run: 1,
					camptix_set_attendance: attending ? 'true' : 'false',
					camptix_filters: this.filterSettings,
					camptix_search: this.keyword || ''
				}
			}).done( function( response ) {
				var confirmView = new camptix.views.BulkConfirmView({
					controller: controller,
					count: response.matched,
					attending: attending
				});

				$(document.body).append( confirmView.render().el );
			}).fail( function( response ) {
				var confirmView = new camptix.views.BulkConfirmView({
					controller: controller,
					count: 0,
					attending: attending,
					error: response && response.error ? response.error : 'not_allowed'
				});

				$(document.body).append( confirmView.render().el );
			});
		},

		/**
		 * Remove all queries from cache.
		 */
		flush: function() {
			this.cache = [];
		}
	});

	// Initialize application.
	camptix.app = new camptix.views.Application();
});