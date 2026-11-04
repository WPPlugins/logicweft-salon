<?php
/**
 * Everything the core needs from a plugin to send its messages.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Messaging;

use Closure;
use InvalidArgumentException;

/**
 * One per plugin (ADR-002 §2). Names (the Action Scheduler hooks and group, email ids, placeholders) come
 * from `prefix`, so two prefixed copies of the core never share one.
 */
final class MessagingDefinition {

	/**
	 * Events by id.
	 *
	 * @var array<string, MessageEvent>
	 */
	public readonly array $events;

	/**
	 * Creates the definition.
	 *
	 * @param string                                          $prefix       Plugin prefix, e.g. "logicweft_salon".
	 * @param list<MessageEvent>                              $events       The plugin's events.
	 * @param Closure(): MessageSettings                      $settings     The owner's settings.
	 * @param Closure(MergeFields): void                      $merge_fields Registers merge fields.
	 * @param Closure(ChannelRegistry): void                  $channels     Registers channels and fires the plugin's hook for add-ons.
	 * @param Closure(): array<string, array<string, string>> $templates    Default text by event, then channel (translated).
	 * @param Closure(string, string, int, string): ?Message  $resolve      Rebuilds a message from (event, subject type, subject id, recipient ref) when it is sent; null when it is gone.
	 * @param SendLog                                         $log          Send log.
	 * @param OptOuts                                         $optouts      Opt-out list.
	 * @param string                                          $salt         Site salt for address hashes (e.g. wp_salt( 'auth' )).
	 * @throws InvalidArgumentException On an invalid prefix, a duplicate event or an empty salt.
	 */
	public function __construct(
		public readonly string $prefix,
		array $events,
		public readonly Closure $settings,
		public readonly Closure $merge_fields,
		public readonly Closure $channels,
		public readonly Closure $templates,
		public readonly Closure $resolve,
		public readonly SendLog $log,
		public readonly OptOuts $optouts,
		public readonly string $salt,
	) {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{1,31}$/', $prefix ) ) {
			throw new InvalidArgumentException( 'Invalid prefix.' );
		}
		if ( '' === $salt ) {
			throw new InvalidArgumentException( 'The address hash needs a salt.' );
		}
		$by_id = array();
		foreach ( $events as $event ) {
			if ( isset( $by_id[ $event->id ] ) ) {
				throw new InvalidArgumentException( 'Duplicate event id.' );
			}
			$by_id[ $event->id ] = $event;
		}
		$this->events = $by_id;
	}
}
