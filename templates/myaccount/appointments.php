<?php
/**
 * My Account → Appointments (plan B7). Override in a theme as `logicweft_salon/myaccount/appointments.php`.
 *
 * @package LogicWeft_Salon
 *
 * @var array<int, array<string, mixed>> $upcoming       Upcoming visits, soonest first.
 * @var array<int, array<string, mixed>> $past           Past visits, newest first.
 * @var array<string, mixed>|null        $last           Last rebookable visit.
 * @var string                           $book_url       Booking page.
 * @var DateTimeZone                     $timezone       Salon time zone.
 * @var bool                             $rebook_enabled Whether rebooking is offered.
 */

defined( 'ABSPATH' ) || exit;

$logicweft_salon_when = static function ( int $timestamp, string $format ) use ( $timezone ): string {
	return (string) wp_date( $format, $timestamp, $timezone );
};
$logicweft_salon_time = (string) get_option( 'time_format' );
$logicweft_salon_date = (string) get_option( 'date_format' );
?>
<div class="lws-account">
	<p class="lws-account__actions">
		<a class="button" href="<?php echo esc_url( $book_url ); ?>"><?php esc_html_e( 'Book new appointment', 'logicweft-salon' ); ?></a>
		<?php if ( $rebook_enabled && null !== $last ) : ?>
			<a class="button" href="<?php echo esc_url( (string) $last['rebook_url'] ); ?>">
				<?php
				echo esc_html(
					'' !== $last['staff']
						/* translators: %s: stylist name or names, e.g. "Priya, Maya". */
						? sprintf( __( 'Rebook last visit with %s', 'logicweft-salon' ), (string) $last['staff'] )
						: __( 'Rebook last visit', 'logicweft-salon' )
				);
				?>
			</a>
		<?php endif; ?>
	</p>

	<h2><?php esc_html_e( 'Upcoming', 'logicweft-salon' ); ?></h2>
	<?php if ( array() === $upcoming ) : ?>
		<p class="lws-account__empty"><?php esc_html_e( 'You have no upcoming appointments.', 'logicweft-salon' ); ?></p>
	<?php endif; ?>
	<?php foreach ( $upcoming as $logicweft_salon_row ) : ?>
		<article class="lws-account__visit">
			<h3>
				<?php echo esc_html( $logicweft_salon_when( (int) $logicweft_salon_row['start'], $logicweft_salon_date . ', ' . $logicweft_salon_time ) ); ?>
				<?php if ( '' !== $logicweft_salon_row['staff'] ) : ?>
					<?php
					/* translators: %s: stylist name or names, e.g. "Priya, Maya". */
					echo esc_html( sprintf( __( 'with %s', 'logicweft-salon' ), (string) $logicweft_salon_row['staff'] ) );
					?>
				<?php endif; ?>
				<mark class="lws-account__status"><?php echo esc_html( (string) $logicweft_salon_row['status_text'] ); ?></mark>
			</h3>
			<p>
				<?php
				/* translators: 1: services, 2: minutes. */
				echo esc_html( sprintf( __( '%1$s · %2$d min', 'logicweft-salon' ), implode( ', ', (array) $logicweft_salon_row['services'] ), (int) $logicweft_salon_row['minutes'] ) );
				?>
			</p>
			<?php
			$logicweft_salon_money = (array) ( $logicweft_salon_row['money'] ?? array() );
			$logicweft_salon_parts = array();
			foreach ( (array) ( $logicweft_salon_money['lines'] ?? array() ) as $logicweft_salon_line ) {
				$logicweft_salon_parts[] = $logicweft_salon_line['label'] . ' ' . $logicweft_salon_line['amountText'];
			}
			if ( array() !== $logicweft_salon_parts && 1 === preg_match( '/[1-9]/', (string) ( $logicweft_salon_money['due'] ?? '' ) ) ) {
				/* translators: %s: amount left to pay. */
				$logicweft_salon_parts[] = sprintf( __( '%s at the salon', 'logicweft-salon' ), $logicweft_salon_money['dueText'] );
			}
			?>
			<?php if ( array() !== $logicweft_salon_parts ) : ?>
				<p class="lws-account__money"><?php echo esc_html( implode( ' · ', $logicweft_salon_parts ) ); ?></p>
			<?php endif; ?>
			<?php foreach ( (array) ( $logicweft_salon_money['notes'] ?? array() ) as $logicweft_salon_note ) : ?>
				<p class="lws-account__money"><?php echo esc_html( (string) $logicweft_salon_note ); ?></p>
			<?php endforeach; ?>
			<p class="lws-account__policy">
				<?php if ( $logicweft_salon_row['can_change'] ) : ?>
					<?php
					/* translators: %s: date and time. */
					echo esc_html( sprintf( __( 'Free changes until %s', 'logicweft-salon' ), $logicweft_salon_when( (int) $logicweft_salon_row['deadline'], $logicweft_salon_date . ', ' . $logicweft_salon_time ) ) );
					?>
				<?php else : ?>
					<?php esc_html_e( 'This booking can no longer be changed online. Please call the salon.', 'logicweft-salon' ); ?>
				<?php endif; ?>
			</p>
			<p class="lws-account__buttons">
				<?php if ( '' !== $logicweft_salon_row['ics'] ) : ?>
					<?php // esc_url() would drop the file's encoded CRLFs; the URL is built from a fixed scheme. ?>
					<a class="button" href="<?php echo esc_attr( (string) $logicweft_salon_row['ics'] ); ?>" download="<?php echo esc_attr( 'booking-' . $logicweft_salon_row['number'] . '.ics' ); ?>"><?php esc_html_e( 'Add to calendar', 'logicweft-salon' ); ?></a>
				<?php endif; ?>
				<?php if ( '' !== (string) ( $logicweft_salon_money['payUrl'] ?? '' ) ) : ?>
					<a class="button" href="<?php echo esc_url( (string) $logicweft_salon_money['payUrl'] ); ?>"><?php esc_html_e( 'Pay the balance', 'logicweft-salon' ); ?></a>
				<?php endif; ?>
				<?php if ( $logicweft_salon_row['can_change'] ) : ?>
					<a class="button" href="<?php echo esc_url( (string) $logicweft_salon_row['manage_url'] ); ?>"><?php esc_html_e( 'Reschedule', 'logicweft-salon' ); ?></a>
					<a class="button" href="<?php echo esc_url( (string) $logicweft_salon_row['manage_url'] ); ?>"><?php esc_html_e( 'Cancel', 'logicweft-salon' ); ?></a>
				<?php elseif ( ! empty( $logicweft_salon_row['late_cancel'] ) ) : ?>
					<a class="button" href="<?php echo esc_url( (string) $logicweft_salon_row['manage_url'] ); ?>"><?php esc_html_e( 'Cancel', 'logicweft-salon' ); ?></a>
				<?php endif; ?>
			</p>
		</article>
	<?php endforeach; ?>

	<h2><?php esc_html_e( 'Past visits', 'logicweft-salon' ); ?></h2>
	<?php if ( array() === $past ) : ?>
		<p class="lws-account__empty"><?php esc_html_e( 'No past visits yet.', 'logicweft-salon' ); ?></p>
	<?php else : ?>
		<table class="shop_table shop_table_responsive lws-account__past">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Date', 'logicweft-salon' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Services', 'logicweft-salon' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Stylist', 'logicweft-salon' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Total', 'logicweft-salon' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'logicweft-salon' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $past as $logicweft_salon_row ) : ?>
					<tr>
						<td data-title="<?php esc_attr_e( 'Date', 'logicweft-salon' ); ?>">
							<?php echo esc_html( $logicweft_salon_when( (int) $logicweft_salon_row['start'], $logicweft_salon_date ) ); ?>
							<?php if ( $logicweft_salon_row['flagged'] ) : ?>
								<mark class="lws-account__status"><?php echo esc_html( (string) $logicweft_salon_row['status_text'] ); ?></mark>
							<?php endif; ?>
						</td>
						<td data-title="<?php esc_attr_e( 'Services', 'logicweft-salon' ); ?>"><?php echo esc_html( implode( ', ', (array) $logicweft_salon_row['services'] ) ); ?></td>
						<td data-title="<?php esc_attr_e( 'Stylist', 'logicweft-salon' ); ?>"><?php echo esc_html( (string) $logicweft_salon_row['staff'] ); ?></td>
						<td data-title="<?php esc_attr_e( 'Total', 'logicweft-salon' ); ?>"><?php echo wp_kses_post( wc_price( (float) $logicweft_salon_row['total'], array( 'currency' => (string) $logicweft_salon_row['currency'] ) ) ); ?></td>
						<td>
							<?php if ( $rebook_enabled && '' !== $logicweft_salon_row['rebook_url'] ) : ?>
								<a href="<?php echo esc_url( (string) $logicweft_salon_row['rebook_url'] ); ?>"><?php esc_html_e( 'Rebook', 'logicweft-salon' ); ?></a>
							<?php endif; ?>
							<?php if ( '' !== $logicweft_salon_row['order_url'] ) : ?>
								<?php echo ( $rebook_enabled && '' !== $logicweft_salon_row['rebook_url'] ) ? ' · ' : ''; ?>
								<a href="<?php echo esc_url( (string) $logicweft_salon_row['order_url'] ); ?>"><?php esc_html_e( 'View order', 'logicweft-salon' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div>
