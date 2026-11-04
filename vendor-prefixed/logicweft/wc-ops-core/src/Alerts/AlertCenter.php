<?php
/**
 * Alerts and snooze.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Alerts;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Plattivo's ActionCenter (its ADR-055) for any plugin (ADR-003 §4): every rule's alert for a scope, most severe
 * first, without the ones the user snoozed. A snooze lasts 30 minutes, per user, in user meta. The meta key and
 * an optional sub-key are the plugin's, so Plattivo keeps its snoozes inside `_plattivo_app_prefs['snoozed']`;
 * a new plugin uses a key of its own (e.g. `_slv_alert_snooze`). The REST routes stay with the plugin.
 */
final class AlertCenter {

	public const SNOOZE_MINUTES = 30;

	private const SEVERITY = array(
		Alert::DANGER => 0,
		Alert::WARN   => 1,
		Alert::INFO   => 2,
	);

	/**
	 * Rules, built on first use.
	 *
	 * @var AlertRules|null
	 */
	private ?AlertRules $registry = null;

	/**
	 * Creates the center.
	 *
	 * @param Closure(AlertRules): void         $register_rules Registers the plugin's rules and fires its hook for add-ons.
	 * @param string                            $meta_key       User meta key holding the snoozes.
	 * @param string|null                       $sub_key        Key inside that meta's array, or null when the meta is the snooze map itself.
	 * @param Closure(): DateTimeImmutable|null $clock       Now; the current UTC time by default.
	 */
	public function __construct(
		private readonly Closure $register_rules,
		private readonly string $meta_key,
		private readonly ?string $sub_key = null,
		private readonly ?Closure $clock = null,
	) {
	}

	/**
	 * The rules.
	 */
	public function rules(): AlertRules {
		if ( null === $this->registry ) {
			$this->registry = new AlertRules();
			( $this->register_rules )( $this->registry );
		}
		return $this->registry;
	}

	/**
	 * Alerts for a user at a scope, most severe first.
	 *
	 * @param int $scope   Scope.
	 * @param int $user_id User.
	 * @return list<array{id: string, rule: string, severity: string, count: int, link: string, data: array<string, mixed>}>
	 */
	public function list( int $scope, int $user_id ): array {
		$now     = $this->now();
		$snoozed = $this->snoozed( $user_id, $now );
		$alerts  = array();
		foreach ( $this->rules()->all() as $id => $rule ) {
			if ( isset( $snoozed[ $id ] ) ) {
				continue;
			}
			$alert = $rule->evaluate( $scope, $now );
			if ( null !== $alert ) {
				$alerts[] = $alert;
			}
		}
		usort( $alerts, static fn( Alert $a, Alert $b ): int => self::SEVERITY[ $a->severity ] <=> self::SEVERITY[ $b->severity ] );
		return array_map( static fn( Alert $alert ): array => $alert->to_array(), $alerts );
	}

	/**
	 * Snoozes a rule for a user for 30 minutes; expired snoozes are dropped on the way.
	 *
	 * @param int    $user_id User.
	 * @param string $rule    Rule id.
	 * @return array{rule: string, until: string}|null Null when there is no such rule.
	 */
	public function snooze( int $user_id, string $rule ): ?array {
		if ( ! isset( $this->rules()->all()[ $rule ] ) ) {
			return null;
		}
		$now              = $this->now();
		$snoozed          = $this->snoozed( $user_id, $now );
		$until            = $now->modify( '+' . self::SNOOZE_MINUTES . ' minutes' )->format( DATE_ATOM );
		$snoozed[ $rule ] = $until;

		if ( null === $this->sub_key ) {
			update_user_meta( $user_id, $this->meta_key, $snoozed );
		} else {
			$meta                   = $this->meta( $user_id );
			$meta[ $this->sub_key ] = $snoozed;
			update_user_meta( $user_id, $this->meta_key, $meta );
		}
		return array(
			'rule'  => $rule,
			'until' => $until,
		);
	}

	/**
	 * The user's unexpired snoozes.
	 *
	 * @param int               $user_id User.
	 * @param DateTimeImmutable $now     Now.
	 * @return array<string, string> Rule => until (ISO 8601).
	 */
	private function snoozed( int $user_id, DateTimeImmutable $now ): array {
		$meta    = $this->meta( $user_id );
		$snoozed = null === $this->sub_key ? $meta : ( $meta[ $this->sub_key ] ?? array() );
		$valid   = array();
		foreach ( is_array( $snoozed ) ? $snoozed : array() as $rule => $until ) {
			if ( is_string( $until ) && false !== strtotime( $until ) && strtotime( $until ) > $now->getTimestamp() ) {
				$valid[ (string) $rule ] = $until;
			}
		}
		return $valid;
	}

	/**
	 * The user meta as an array.
	 *
	 * @param int $user_id User.
	 * @return array<mixed>
	 */
	private function meta( int $user_id ): array {
		$meta = get_user_meta( $user_id, $this->meta_key, true );
		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Now, in UTC.
	 */
	private function now(): DateTimeImmutable {
		return null === $this->clock ? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) : ( $this->clock )();
	}
}
