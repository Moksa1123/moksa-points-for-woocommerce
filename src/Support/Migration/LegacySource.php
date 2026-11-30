<?php

declare( strict_types=1 );

namespace Moksafopoi\Support\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * A previous points system the importer can read from. Implementations only read; they never write to
 * the other system.
 */
interface LegacySource {

	/** Short machine name, used in refs (`{name}:lot:…`). */
	public function name(): string;

	/** Human-readable name with version, for the screen. */
	public function label(): string;

	/** Whether the other system is installed and active, so it can be read. */
	public function available(): bool;

	/**
	 * One member's figures.
	 *
	 * @return array{balance:int,collected:int,rewarded:int,used:int,level:string,levels_reached:array<int,int>,birthday_year:int,signup_rewarded:bool,profile_done?:bool,has_data:bool}
	 */
	public function member( int $user_id ): array;

	/**
	 * One member's history, oldest first.
	 *
	 * @return array<int,array{id:int,action:string,order_id:int,amount:int,date_earning:string,cancelled:string,description:string,info:string}>
	 */
	public function history( int $user_id ): array;

	/**
	 * The other system's tiers.
	 *
	 * `image_id` is a usable picture in this site's media library (0 = none), `image_set` whether the
	 * other system had a picture at all, `color` a hex colour or ''.
	 *
	 * @return array<int,array{id:int,label:string,threshold:int,reward:int,image_id?:int,image_set?:bool,color?:string}>
	 */
	public function levels(): array;

	/** Days after which earned points expire there (0 = they never expire). */
	public function expiry_days(): int;

	/**
	 * Settings worth showing side by side with ours (label => value).
	 *
	 * @return array<string,string>
	 */
	public function settings_summary(): array;
}
