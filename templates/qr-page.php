<?php
/**
 * The pages QR codes open: join the walk-in queue, or book your next visit (plan B9, ADR-037).
 *
 * @package LogicWeft_Salon
 *
 * @var array<string, mixed> $logicweft_salon_qr Page data from LogicWeft\Salon\Qr\QrPages.
 */

defined( 'ABSPATH' ) || exit;

$logicweft_salon_values = isset( $logicweft_salon_qr['values'] ) && is_array( $logicweft_salon_qr['values'] ) ? $logicweft_salon_qr['values'] : array();
$logicweft_salon_status = isset( $logicweft_salon_qr['status'] ) && is_array( $logicweft_salon_qr['status'] ) ? $logicweft_salon_qr['status'] : null;
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo esc_html( $logicweft_salon_qr['title'] . ' – ' . get_bloginfo( 'name' ) ); ?></title>
<?php wp_head(); ?>
</head>
<body class="lws-qr-page">
<main class="lws-app lws-qr">
	<p class="lws-qr__site"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>
	<h1 class="lws-qr__title"><?php echo esc_html( $logicweft_salon_qr['title'] ); ?></h1>
	<?php if ( isset( $logicweft_salon_qr['booking'] ) ) : ?>
		<?php
		echo wp_kses(
			(string) $logicweft_salon_qr['booking'],
			array(
				'div' => array(
					'class'            => true,
					'data-lws-booking' => true,
				),
				'p'   => array( 'class' => true ),
			)
		);
		?>
	<?php elseif ( null !== $logicweft_salon_status ) : ?>
		<div class="lws-qr__status" role="status">
			<?php if ( 'waiting' === $logicweft_salon_status['state'] ) : ?>
				<p><?php esc_html_e( 'You are in the queue.', 'logicweft-salon' ); ?></p>
				<p class="lws-qr__big">
					<?php
					/* translators: %d: position in the queue. */
					echo esc_html( sprintf( __( 'No. %d', 'logicweft-salon' ), (int) $logicweft_salon_status['position'] ) );
					?>
				</p>
				<?php if ( null !== $logicweft_salon_status['wait'] ) : ?>
					<p>
						<?php
						echo esc_html(
							null !== $logicweft_salon_status['at']
								/* translators: 1: minutes, 2: time, e.g. 14:30. */
								? sprintf( __( 'Estimated wait: about %1$d min (around %2$s).', 'logicweft-salon' ), (int) $logicweft_salon_status['wait'], (string) $logicweft_salon_status['at'] )
								/* translators: %d: minutes. */
								: sprintf( __( 'Estimated wait: about %d min.', 'logicweft-salon' ), (int) $logicweft_salon_status['wait'] )
						);
						?>
					</p>
				<?php else : ?>
					<p><?php esc_html_e( 'We will work out your wait as soon as a stylist is free.', 'logicweft-salon' ); ?></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'We will send you a message when your chair is ready.', 'logicweft-salon' ); ?></p>
			<?php elseif ( 'ready' === $logicweft_salon_status['state'] ) : ?>
				<p class="lws-qr__big"><?php esc_html_e( 'Your chair is ready', 'logicweft-salon' ); ?></p>
				<?php if ( null !== $logicweft_salon_status['staff'] ) : ?>
					<p>
						<?php
						/* translators: %s: stylist name. */
						echo esc_html( sprintf( __( '%s is ready for you. Come to reception.', 'logicweft-salon' ), (string) $logicweft_salon_status['staff'] ) );
						?>
					</p>
				<?php endif; ?>
			<?php elseif ( 'seated' === $logicweft_salon_status['state'] ) : ?>
				<p><?php esc_html_e( 'You are in the chair. Enjoy your visit.', 'logicweft-salon' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'You are no longer in the queue. Ask at reception if this is wrong.', 'logicweft-salon' ); ?></p>
			<?php endif; ?>
			<p><a class="lws-btn lws-btn--secondary" href="<?php echo esc_url( (string) $logicweft_salon_qr['again'] ); ?>"><?php esc_html_e( 'Check again', 'logicweft-salon' ); ?></a></p>
		</div>
	<?php elseif ( ! empty( $logicweft_salon_qr['closed'] ) ) : ?>
		<p><?php esc_html_e( 'The walk-in queue is closed. Ask at reception.', 'logicweft-salon' ); ?></p>
		<p><a class="lws-btn lws-btn--secondary" href="<?php echo esc_url( LogicWeft\Salon\Qr\QrPages::url( LogicWeft\Salon\Qr\QrPages::BOOK ) ); ?>"><?php esc_html_e( 'Book a visit instead', 'logicweft-salon' ); ?></a></p>
	<?php else : ?>
		<?php if ( isset( $logicweft_salon_qr['error'] ) ) : ?>
			<p class="lws-qr__error" role="alert"><?php echo esc_html( (string) $logicweft_salon_qr['error'] ); ?></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( LogicWeft\Salon\Qr\QrPages::url( LogicWeft\Salon\Qr\QrPages::JOIN ) ); ?>">
			<?php wp_nonce_field( LogicWeft\Salon\Qr\QrPages::NONCE, '_logicweft_salon_nonce', false ); ?>
			<label class="lws-field">
				<span class="lws-field__label"><?php esc_html_e( 'Your name', 'logicweft-salon' ); ?></span>
				<input class="lws-input" type="text" name="name" required maxlength="200" autocomplete="name" value="<?php echo esc_attr( (string) ( $logicweft_salon_values['name'] ?? '' ) ); ?>">
			</label>
			<label class="lws-field">
				<span class="lws-field__label"><?php esc_html_e( 'Mobile number', 'logicweft-salon' ); ?></span>
				<input class="lws-input" type="tel" name="phone" required maxlength="30" autocomplete="tel" value="<?php echo esc_attr( (string) ( $logicweft_salon_values['phone'] ?? '' ) ); ?>">
				<span class="lws-field__hint"><?php esc_html_e( 'We send a message when your chair is ready.', 'logicweft-salon' ); ?></span>
			</label>
			<label class="lws-field">
				<span class="lws-field__label"><?php esc_html_e( 'Service', 'logicweft-salon' ); ?></span>
				<select class="lws-input" name="service" required>
					<option value=""><?php esc_html_e( 'Choose a service', 'logicweft-salon' ); ?></option>
					<?php foreach ( $logicweft_salon_qr['services'] as $logicweft_salon_service ) : ?>
						<option value="<?php echo esc_attr( (string) $logicweft_salon_service['id'] ); ?>" <?php selected( (int) ( $logicweft_salon_values['service'] ?? 0 ), $logicweft_salon_service['id'] ); ?>><?php echo esc_html( $logicweft_salon_service['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label class="lws-field">
				<span class="lws-field__label"><?php esc_html_e( 'Stylist', 'logicweft-salon' ); ?></span>
				<select class="lws-input" name="staff">
					<option value="0"><?php esc_html_e( 'Anyone available', 'logicweft-salon' ); ?></option>
					<?php foreach ( $logicweft_salon_qr['staff'] as $logicweft_salon_stylist ) : ?>
						<option value="<?php echo esc_attr( (string) $logicweft_salon_stylist['id'] ); ?>" <?php selected( (int) ( $logicweft_salon_values['staff'] ?? 0 ), $logicweft_salon_stylist['id'] ); ?>><?php echo esc_html( $logicweft_salon_stylist['name'] ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<button class="lws-btn lws-btn--primary" type="submit"><?php esc_html_e( 'Join the queue', 'logicweft-salon' ); ?></button>
		</form>
	<?php endif; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
