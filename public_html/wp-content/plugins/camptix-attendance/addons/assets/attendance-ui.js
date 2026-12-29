var camptix = camptix || {};

jQuery(document).ready(function($){

	camptix.models = camptix.models || {};
	camptix.views = camptix.views || {};
	camptix.collections = camptix.collections || {};

	/**
	 * Keyboard behaviour shared by the modals.
	 *
	 * Escape closes the modal, Tab and Shift+Tab stay inside it, and focus goes
	 * back to where it was (or to `options.returnFocus`) once it closes.
	 */
	camptix.modalKeyboard = {
		focusableSelector: 'a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"])',

		/**
		 * Start handling keys. Safe to call again when the modal re-renders.
		 */
		openModal: function() {
			var view = this;

			if ( ! this.modalOpen ) {
				this.modalOpen = true;
				this.focusBeforeOpen = document.activeElement;

				$( document ).on( 'keydown.camptixModal' + this.cid, function( event ) {
					view.onModalKeydown( event );
				} );
			}

			// Wait until the view is in the document before moving focus into it.
			_.defer( function() {
				if ( view.modalOpen ) {
					view.$( view.focusableSelector ).filter( ':visible' ).first().trigger( 'focus' );
				}
			} );
		},

		/**
		 * Stop handling keys and put focus back.
		 */
		closeModal: function() {
			var target;

			if ( ! this.modalOpen ) {
				return;
			}

			this.modalOpen = false;
			$( document ).off( 'keydown.camptixModal' + this.cid );

			target = _.isFunction( this.returnFocus ) ? this.returnFocus() : this.focusBeforeOpen;

			if ( target && target.focus && $.contains( document.documentElement, target ) ) {
				target.focus();
			}
		},

		onModalKeydown: function( event ) {
			var $focusable, first, last, active;

			if ( 'Escape' === event.key || 'Esc' === event.key || 27 === event.keyCode ) {
				event.preventDefault();
				this.close();
				return;
			}

			if ( 'Tab' !== event.key && 9 !== event.keyCode ) {
				return;
			}

			$focusable = this.$( this.focusableSelector ).filter( ':visible' );

			if ( ! $focusable.length ) {
				event.preventDefault();
				return;
			}

			first = $focusable.get( 0 );
			last = $focusable.get( -1 );
			active = document.activeElement;

			if ( event.shiftKey && ( active === first || ! $.contains( this.el, active ) ) ) {
				event.preventDefault();
				last.focus();
			} else if ( ! event.shiftKey && ( active === last || ! $.contains( this.el, active ) ) ) {
				event.preventDefault();
				first.focus();
			}
		}
	};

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
		toggle: function( attended ) {
			this.save({ status: attended });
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

				return wp.ajax.send( options ).done( function() { model.trigger( 'camptix:sync:end' ); } );

			} else if ( method == 'update' ) {
				options.data = _.extend( options.data || {}, {
					camptix_action: 'sync-model',
					camptix_set_attendance: this.get( 'status' ),
					camptix_id: this.id
				});

				return wp.ajax.send( options ).done( function() { model.trigger( 'camptix:sync:end' ) } );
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
			var attendeeData = _.extend( this.model.toJSON(), { sort: this.controller.filterSettings.sort } ),
				hadFocus = $.contains( this.el, document.activeElement );

			this.$el.html( this.template( attendeeData ) );

			// The save's response re-renders the row, so keep keyboard focus on it.
			if ( hadFocus ) {
				this.$( '.toggle' ).trigger( 'focus' );
			}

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

			var view = this;
			var toggleView = new camptix.views.AttendeeToggleView({
				model: this.model,
				controller: this.controller,

				// The row re-renders when the status changes, so look the link up again on close.
				returnFocus: function() {
					return view.$( '.toggle' ).get( 0 );
				}
			});
			$(document.body).append( toggleView.render().el );
		}
	});

	/**
	 * Attendee Toggle View
	 *
	 * The modal that pops up when an attendee is selected
	 * from the list. Here you can toggle their status.
	 */
	camptix.views.AttendeeToggleView = Backbone.View.extend( _.extend( {}, camptix.modalKeyboard, {
		className: 'attendee-toggle-wrap',

		attributes: {
			role: 'dialog',
			'aria-modal': 'true'
		},

		template: wp.template( 'attendee-toggle' ),

		events: {
			'fastClick .yes': 'yes',
			'fastClick .no': 'no',
			'fastClick .close': 'close'
		},

		initialize: function( options ) {
			this.controller = options.controller;
			this.returnFocus = options.returnFocus;
			this.$overlay = $('.overlay');
		},

		/**
		 * Render modal.
		 */
		render: function() {
			this.$el.html( this.template( _.extend( this.model.toJSON(), { eventName: _camptixAttendanceEventName } ) ) );
			this.$overlay.show();
			this.openModal();
			return this;
		},

		/**
		 * Set to attending.
		 */
		yes: function() {
			this.controller.trigger( 'flush' );

			if ( ! this.model.get( 'status' ) ) {
				this.controller.adjustStats( 1 );
			}

			this.controller.reconcileStatsAfterSave( this.model );
			this.model.toggle( true );
			return this.close();
		},

		/**
		 * Set to not attending.
		 */
		no: function() {
			this.controller.trigger( 'flush' );

			if ( this.model.get( 'status' ) ) {
				this.controller.adjustStats( -1 );
			}

			this.controller.reconcileStatsAfterSave( this.model );
			this.model.toggle( false );
			return this.close();
		},

		/**
		 * Close modal without changing any settings.
		 */
		close: function() {
			this.$overlay.hide();
			this.remove();
			this.closeModal();
			this.trigger( 'closed' );
			return false;
		}
	} ) );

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
	camptix.views.BulkConfirmView = Backbone.View.extend( _.extend( {}, camptix.modalKeyboard, {
		className: 'attendee-toggle-wrap',

		attributes: {
			role: 'dialog',
			'aria-modal': 'true'
		},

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
			this.openModal();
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
			this.closeModal();
			return false;
		}
	} ) );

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
			this.$loading = this.$list.find( '.loading' );

			this.on( 'search', _.debounce( this.search, 350 ), this );
			this.on( 'flush', this.flush, this );
			this.on( 'more:toggle', this.moreToggle, this );
			this.on( 'filter', this.filter, this );
			this.on( 'bulk', this.bulkMark, this );

			this.setupCollection();

			// Before the scanner, so the count still works if the camera fails to start.
			this.setupStats();

			if ( window._camptixAttendanceQRScanning ) {
				this.qr();
			}
		},

		/**
		 * Show the check-in count in the header and keep it current.
		 *
		 * Check-ins made on this device change it right away. Check-ins made on other
		 * devices arrive with a poll every 30 seconds, skipped while the page is hidden.
		 */
		setupStats: function() {
			this.stats = { attended: 0, total: 0, loaded: false };
			this.statsEpoch = 0;
			this.statsRequest = null;
			this.$count = this.$header.find( '.attendance-count' );

			this.pollStats = _.bind( this.pollStats, this );

			// One fresh count after a burst of check-ins on this device.
			this.reconcileStats = _.debounce( _.bind( this.fetchStats, this, true ), 1000 );
			setInterval( this.pollStats, 30000 );
			$( document ).on( 'visibilitychange', this.pollStats );

			this.fetchStats();
		},

		/**
		 * Fetch the stats unless the page is in the background.
		 */
		pollStats: function() {
			if ( ! document.hidden ) {
				this.fetchStats();
			}
		},

		/**
		 * Ask the server for the check-in count. A failed request keeps the last one.
		 *
		 * Only one request runs at a time, so a slow network can't pile them up in front
		 * of check-ins. Pass force after a change on the server, like a bulk update, to
		 * ignore an older request that's still running.
		 */
		fetchStats: function( force ) {
			var app = this, epoch, request;

			if ( force ) {
				this.statsEpoch++;
			} else if ( this.statsRequest ) {
				return this.statsRequest;
			}

			epoch = this.statsEpoch;

			request = wp.ajax.send( {
				type: 'GET',
				timeout: 15000,
				data: {
					action: 'camptix-attendance',
					camptix_action: 'sync-stats',
					camptix_secret: _camptixAttendanceSecret
				}
			} );

			this.statsRequest = request;

			request.always( function() {
				if ( app.statsRequest === request ) {
					app.statsRequest = null;
				}
			} );

			return request.done( function( response ) {
				// A check-in on this device since the request went out makes the answer out of date.
				if ( epoch !== app.statsEpoch ) {
					return;
				}

				app.stats = {
					attended: parseInt( response.attended, 10 ) || 0,
					total: parseInt( response.total, 10 ) || 0,
					loaded: true
				};
				app.renderStats();
			} );
		},

		/**
		 * Ask for a fresh count once a check-in on this device is saved.
		 *
		 * The local change is only a guess: a poll can land before the save does, or the
		 * attendee may already have been checked in on another device.
		 */
		reconcileStatsAfterSave: function( model ) {
			if ( this.reconcileStats ) {
				this.listenToOnce( model, 'camptix:sync:end', this.reconcileStats );
			}
		},

		/**
		 * Change the count after a check-in on this device, until the next poll confirms it.
		 */
		adjustStats: function( delta ) {
			if ( ! this.stats || ! this.stats.loaded ) {
				return;
			}

			this.statsEpoch++;
			this.stats.attended = Math.min( this.stats.total, Math.max( 0, this.stats.attended + delta ) );
			this.renderStats();
		},

		renderStats: function() {
			var attended = this.stats.attended,
				total = this.stats.total;

			this.$count.find( '.attendance-count-text' ).text( attended + '/' + total );
			this.$count.find( '.attendance-count-sr' ).text( attended + ' of ' + total + ' checked in' );
			this.$header.find( '.attendance-count-fill' ).css( 'width', total ? Math.round( attended / total * 100 ) + '%' : '0%' );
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
		 * Remove everything from the list, flush all caches
		 * and setup a new collection with the current settings.
		 */
		refresh: function() {
			this.$menu.removeClass( 'dropdown' );
			delete this.collection;
			this.flush();
			this.setupCollection();
			this.fetchStats( true );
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

				that.playSound( 'beep' );
				$( document.body ).append( toggleView.render().el );

				// Scan the next person once the volunteer has dealt with this one.
				toggleView.once( 'closed', function() {
					that.lastScan = null;
					that.scanner.resume();
				} );
			} ).fail( function( message ) {
				that.playSound( 'blm' );
				that.showScanMessage( 'string' === typeof message ? message : 'Something went wrong. Please try again.', true );

				// Allow the same code again after a moment, e.g. once it has been fixed.
				setTimeout( function() {
					that.lastScan = null;
					that.scanner.resume();
				}, 3000 );
			} );
		},

		/**
		 * Play a sound, if the sounds have loaded.
		 *
		 * They load after everything else, so on a slow or dropped connection a scan has to work without them.
		 *
		 * @param {string} name
		 */
		playSound: function( name ) {
			if ( window._camptixAttendanceSounds ) {
				window._camptixAttendanceSounds[ name ]();
			}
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