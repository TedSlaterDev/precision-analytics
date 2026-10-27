<?php
declare( strict_types=1 );

namespace OrchardGrove\PrecisionAnalytics\Reader;

use OrchardGrove\PrecisionAnalytics\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * The "Trending Now" sidebar widget: numbered rows with small images.
 * On an article whose end-of-article box is on, it shows the stories after
 * those, and it is hidden on small screens (where the sidebar falls below
 * the article and the end-of-article box already shows them).
 */
final class Widget extends \WP_Widget {

	public function __construct() {
		parent::__construct(
			'pa_trending',
			__( 'Trending Now (Precision Analytics)', 'precision-analytics' ),
			[
				'classname'   => 'pa-trending-widget',
				'description' => __( 'The stories with the most views right now, from the site view counter.', 'precision-analytics' ),
			]
		);
	}

	/**
	 * @param array<string,mixed> $args
	 * @param array<string,mixed> $instance
	 */
	public function widget( $args, $instance ): void {
		$box = Reader::sidebarBox( Plugin::instance()->options(), max( 1, min( 10, (int) ( $instance['count'] ?? 5 ) ) ) );
		if ( '' === $box ) {
			return;
		}
		$title = (string) ( $instance['title'] ?? __( 'Trending Now', 'precision-analytics' ) );
		echo $args['before_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput -- theme markup.
		if ( '' !== $title ) {
			echo ( $args['before_title'] ?? '' ) . esc_html( $title ) . ( $args['after_title'] ?? '' ); // phpcs:ignore WordPress.Security.EscapeOutput -- theme markup.
		}
		echo $box; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in Render.
		echo $args['after_widget'] ?? ''; // phpcs:ignore WordPress.Security.EscapeOutput -- theme markup.
	}

	/** @param array<string,mixed> $instance */
	public function form( $instance ): string {
		$title = (string) ( $instance['title'] ?? __( 'Trending Now', 'precision-analytics' ) );
		$count = (int) ( $instance['count'] ?? 5 );
		echo '<p><label for="' . esc_attr( $this->get_field_id( 'title' ) ) . '">' . esc_html__( 'Title:', 'precision-analytics' ) . '</label>'
			. '<input class="widefat" id="' . esc_attr( $this->get_field_id( 'title' ) ) . '" name="' . esc_attr( $this->get_field_name( 'title' ) ) . '" type="text" value="' . esc_attr( $title ) . '"></p>';
		echo '<p><label for="' . esc_attr( $this->get_field_id( 'count' ) ) . '">' . esc_html__( 'Stories:', 'precision-analytics' ) . '</label> '
			. '<input class="tiny-text" id="' . esc_attr( $this->get_field_id( 'count' ) ) . '" name="' . esc_attr( $this->get_field_name( 'count' ) ) . '" type="number" min="1" max="10" value="' . esc_attr( (string) $count ) . '"></p>';
		return '';
	}

	/**
	 * @param array<string,mixed> $new_instance
	 * @param array<string,mixed> $old_instance
	 * @return array<string,mixed>
	 */
	public function update( $new_instance, $old_instance ): array {
		return [
			'title' => sanitize_text_field( (string) ( $new_instance['title'] ?? '' ) ),
			'count' => max( 1, min( 10, (int) ( $new_instance['count'] ?? 5 ) ) ),
		];
	}
}
