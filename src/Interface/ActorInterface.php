<?php

namespace App\Interface;

use App\Enum\EquipResult;
use App\Action\Condition\ConditionObject;
use Classes\Item;

/** A character as the rules see it: what conditions read and outcomes change. */
interface ActorInterface
{
  /** @var int */
  public $id { get; }
  /** Stored state: name, malus, player_type... */
  public object $data { get; }
  /** @var object|null computed characteristics, by code */
  public $caracs { get; set; }
  /** @var object|null tile, once getCoords() has read it */
  public $coords { get; }
  /** @var object worn items, by slot */
  public $emplacements { get; }
  /** @var mixed PlayerService */
  public $playerService { get; }
  /** @var mixed PlayerPassiveService, or its simulated twin */
  public $playerPassiveService { get; }
  /** @var \App\Service\EffectService */
  public $effectService { get; }

  public function getId(): int;
  public function isSimulated(): bool;
  public function have_effect(string $name): int;
  /** @return list<string> effects the new one cancelled */
  public function add_effect($name, $duration=1, int $value=1, bool $stackable=false, bool $degressive=false): array;
  public function end_effect(string $name): void;
  /** @return int how many effects ended */
  public function purge_effects(): int;
  public function have_option(string $name): int;
  public function have_effects_to_purge(): bool;

  /** @return list<\App\Entity\PlayerEffect> effets portés (catalogue via EffectService) */
  public function getEffects(): array;
  public function get_caracs(bool $nude=false): bool;
  /** Null when it stands nowhere: shelved off the world, or held by something shelved. */
  public function getCoords(bool $refresh = true): ?object;
  public function getRemaining(string $trait): int;
  public function equip(Item $item, bool $doNotRefresh = false, ?int $instanceId = null, ?bool $clickedEquippedLine = null, bool $bagGuard = false): EquipResult;
  /** Puts units of a stack down on the actor's tile. */
  public function drop(Item $item, int $n): void;
  public function end_action(string $name): void;
  public function getMunition(Item $object, bool $equiped=false): ?Item;
  public function putBonus($bonus) : bool;
  public function put_malus($malus): void;
  public function put_pf(int $pf): void;
  public function put_xp(int $xp): void;
  public function put_assist(ActorInterface $target, int $damages): void;
  public function change_god(ActorInterface $god): void;
  public function putEnergie($bonus) : void;
  public function go($goCoords);
  public function get_action_xp($target);
  public function getPush(ActorInterface $target, ?ConditionObject $conditionObject = null, string $actorTrait = 'f', int $actorBonus = 0): bool;
  public function isOnTileType(string $type): bool;
  public function get_data(bool $forceRefresh=true);
  public function getRace(): string;
  public function refresh_data(): void;
  public function refresh_caracs(): void;
  public function get_upgrades();
  public function getPassives(int $id): array;
  /** Sum of the actor's passives on $trait (optionally on given sides) whose conditions hold. */
  public function traitBonus(string $trait, ?array $types = null, ?ConditionObject $conditionObject = null): int;
  public function getEquipedItems(): array;
  /** Worn items by slot; a two-handed item fills main1 and main2. */
  public function getEmplacements(): object;
  public function hasMagicalItemEquipped(): bool;
  public function getEquipedItemsEffects(): array;
}
