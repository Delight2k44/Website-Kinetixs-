<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Widget zur Platzierung eines Ad-Blocks in Widget-Bereichen.
 */
class Adjet_Widget extends WP_Widget {

	/**
	 * Konstruktor.
	 */
	public function __construct() {
		parent::__construct(
			'adjet_widget',
			__( 'Hafenstudios Ads', 'hafenstudios-ads' ),
			array(
				'description' => __( 'Displays a configured ad block.', 'hafenstudios-ads' ),
			)
		);
	}

	/**
	 * Frontend-Ausgabe.
	 *
	 * @param array $args     Widget-Argumente.
	 * @param array $instance Gespeicherte Werte.
	 */
	public function widget( $args, $instance ) {
		$block_id = isset( $instance['block_id'] ) ? absint( $instance['block_id'] ) : 0;
		$block    = Adjet_Data::get_block( $block_id );

		// Gemeinsamer Guard aller manuellen Ausspielwege (inkl. Zeitplan).
		if ( ! Adjet_Data::can_render_manual( $block ) ) {
			return;
		}

		$html = Adjet_Inserter::instance()->render_block( $block );
		if ( '' === $html ) {
			return;
		}

		echo $args['before_widget']; // phpcs:ignore WordPress.Security.EscapeOutput
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput
		echo $args['after_widget'];  // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Backend-Formular.
	 *
	 * @param array $instance Gespeicherte Werte.
	 */
	public function form( $instance ) {
		$selected = isset( $instance['block_id'] ) ? absint( $instance['block_id'] ) : 0;
		$blocks   = Adjet_Data::get_blocks();
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'block_id' ) ); ?>">
				<?php esc_html_e( 'Ad block:', 'hafenstudios-ads' ); ?>
			</label>
			<select
				class="widefat"
				id="<?php echo esc_attr( $this->get_field_id( 'block_id' ) ); ?>"
				name="<?php echo esc_attr( $this->get_field_name( 'block_id' ) ); ?>">
				<option value="0"><?php esc_html_e( '— Select —', 'hafenstudios-ads' ); ?></option>
				<?php foreach ( $blocks as $block ) : ?>
					<option value="<?php echo esc_attr( $block['id'] ); ?>" <?php selected( $selected, $block['id'] ); ?>>
						<?php echo esc_html( $block['name'] ? $block['name'] : '#' . $block['id'] ); ?>
					</option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
	}

	/**
	 * Werte speichern.
	 *
	 * @param array $new_instance Neue Werte.
	 * @param array $old_instance Alte Werte.
	 * @return array
	 */
	public function update( $new_instance, $old_instance ) {
		$instance             = array();
		$instance['block_id'] = isset( $new_instance['block_id'] ) ? absint( $new_instance['block_id'] ) : 0;
		return $instance;
	}
}
