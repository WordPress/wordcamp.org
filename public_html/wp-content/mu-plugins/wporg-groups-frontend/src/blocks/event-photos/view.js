/**
 * Event Photos block — removing a photo (#2469).
 *
 * @package WordCamp\Groups\Frontend
 */

import { store, getContext } from '@wordpress/interactivity';
import { restFetch } from '../../components/same-origin';

store( 'wporg/event-photos', {
	actions: {
		async remove() {
			const ctx = getContext();

			// eslint-disable-next-line no-alert
			if ( ctx.loading || ! window.confirm( ctx.confirm ) ) {
				return;
			}

			ctx.loading = true;
			ctx.errorMessage = '';

			try {
				const resp = await restFetch( ctx.api, ctx.route, {
					method: 'DELETE',
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': ctx.restNonce },
				} );

				if ( ! resp.ok ) {
					throw new Error( resp.statusText );
				}

				// Reload so the remaining photos are renumbered.
				window.location.reload();
			} catch {
				ctx.errorMessage = ctx.error;
				ctx.loading = false;
			}
		},
	},
} );
