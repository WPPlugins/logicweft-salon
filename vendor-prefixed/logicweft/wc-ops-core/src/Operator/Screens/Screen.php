<?php
/**
 * One Operator App screen.
 *
 * @package WcOpsCore
 */

declare(strict_types=1);

namespace LogicWeft\Salon\Vendor\WcOpsCore\Operator\Screens;

/**
 * A screen's metadata (ADR-001 §4). Its component lives in the app bundle, or in the script module named
 * by `module` when an add-on plugin provides it.
 */
final class Screen {

	public const BAR  = 'bar';
	public const MORE = 'more';

	/**
	 * Creates the screen; ScreenRegistry::register() validates the values.
	 *
	 * @param string      $id         Key, e.g. "today".
	 * @param string      $path       Route, e.g. "/today".
	 * @param string      $label      Translated tab label.
	 * @param string      $capability Needed to see and open it.
	 * @param string      $placement  BAR (bar first, More when the bar is full) or MORE (always under More).
	 * @param int         $priority   Lower comes first.
	 * @param string|null $module     Script module id that provides the component, or null for the app's own.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $path,
		public readonly string $label,
		public readonly string $capability,
		public readonly string $placement,
		public readonly int $priority,
		public readonly ?string $module,
	) {
	}

	/**
	 * Shape sent to the app.
	 *
	 * @param string $slot Where the screen shows for this user: BAR or MORE.
	 * @return array{id: string, path: string, label: string, capability: string, slot: string, module: string|null}
	 */
	public function to_array( string $slot ): array {
		return array(
			'id'         => $this->id,
			'path'       => $this->path,
			'label'      => $this->label,
			'capability' => $this->capability,
			'slot'       => $slot,
			'module'     => $this->module,
		);
	}
}
