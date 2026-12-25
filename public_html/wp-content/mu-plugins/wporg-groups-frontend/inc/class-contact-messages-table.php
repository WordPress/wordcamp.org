<?php
/**
 * The message list on the wp-admin Contact messages page.
 *
 * @package WordCamp\Groups\Frontend
 */

namespace WordCamp\Groups\Frontend\Contact\Admin;

use WordCamp\Groups\Frontend\Contact;
use WP_List_Table;
use WP_Post;
use WP_Query;

defined( 'WPINC' ) || die();

/**
 * Lists saved contact messages.
 */
class Messages_Table extends WP_List_Table {

	const PER_PAGE = 20;

	/**
	 * The view being shown, a key of `get_views()`.
	 *
	 * @var string
	 */
	public $view = 'inbox';

	/**
	 * Read the view from the URL.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'message',
				'plural'   => 'messages',
			)
		);

		$view = sanitize_key( $_GET['view'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks what to show.

		if ( isset( get_views()[ $view ] ) ) {
			$this->view = $view;
		}
	}

	/**
	 * Query one view's messages.
	 */
	private function query( string $view, array $args ): WP_Query {
		return new WP_Query(
			array_merge(
				array( 'post_type' => Contact\POST_TYPE ),
				get_views()[ $view ]['query'],
				$args
			)
		);
	}

	/**
	 * Load the current page of messages.
	 */
	public function prepare_items() {
		$search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only filters the list.
		$query  = $this->query(
			$this->view,
			array(
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $this->get_pagenum(),
				's'              => $search,
			)
		);

		$this->items           = $query->posts;
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'name' );

		$this->set_pagination_args(
			array(
				'total_items' => $query->found_posts,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * The columns.
	 */
	public function get_columns() {
		return array(
			'cb'      => '<input type="checkbox">',
			'name'    => __( 'From', 'wordcamporg' ),
			'message' => __( 'Message', 'wordcamporg' ),
			'date'    => __( 'Date', 'wordcamporg' ),
		);
	}

	/**
	 * The Messages, Spam and Trash links, with counts.
	 */
	protected function get_views() {
		$links = array();

		foreach ( get_views() as $view => $data ) {
			$count = $this->query(
				$view,
				array(
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			)->found_posts;

			$links[ $view ] = array(
				'url'     => get_url( array( 'view' => $view ) ),
				'label'   => sprintf( '%s <span class="count">(%s)</span>', esc_html( $data['label'] ), number_format_i18n( $count ) ),
				'current' => $view === $this->view,
			);
		}

		return $this->get_views_links( $links );
	}

	/**
	 * The same actions as each row, for the ticked ones.
	 */
	protected function get_bulk_actions() {
		return get_actions( $this->view );
	}

	/**
	 * The row's checkbox.
	 *
	 * @param WP_Post $item Message.
	 */
	protected function column_cb( $item ) {
		return sprintf(
			'<input type="checkbox" name="message_id[]" value="%1$d" aria-label="%2$s">',
			$item->ID,
			/* translators: %s: sender's name. */
			esc_attr( sprintf( __( 'Select the message from %s', 'wordcamporg' ), Contact\get_message_fields( $item )['name'] ) )
		);
	}

	/**
	 * The sender.
	 *
	 * @param WP_Post $item Message.
	 */
	protected function column_name( $item ) {
		$fields = Contact\get_message_fields( $item );

		return sprintf( '<strong>%s</strong><br>%s', esc_html( $fields['name'] ), esc_html( $fields['email'] ) );
	}

	/**
	 * The actions under the sender.
	 *
	 * @param WP_Post $item        Message.
	 * @param string  $column_name Current column.
	 * @param string  $primary     Primary column.
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $column_name !== $primary ) {
			return '';
		}

		$actions = array();

		if ( 'inbox' === $this->view ) {
			$reply_url        = get_reply_url( Contact\get_message_fields( $item )['email'] );
			$actions['reply'] = sprintf( '<a href="%s">%s</a>', esc_url( $reply_url ), esc_html__( 'Reply by email', 'wordcamporg' ) );
		}

		foreach ( get_actions( $this->view ) as $action => $label ) {
			$actions[ $action ] = sprintf( '<a href="%s">%s</a>', esc_url( get_action_url( $action, $item ) ), esc_html( $label ) );
		}

		return $this->row_actions( $actions );
	}

	/**
	 * The whole message.
	 *
	 * @param WP_Post $item Message.
	 */
	protected function column_message( $item ) {
		return nl2br( esc_html( Contact\get_message_fields( $item )['message'] ) );
	}

	/**
	 * When it was sent.
	 *
	 * @param WP_Post $item Message.
	 */
	protected function column_date( $item ) {
		return esc_html( get_the_date( '', $item ) . ' ' . get_the_time( '', $item ) );
	}

	/**
	 * Shown when a view is empty.
	 */
	public function no_items() {
		esc_html_e( 'No messages found.', 'wordcamporg' );
	}
}
