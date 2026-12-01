<?php

/**
 *
 *  ____                           _   _  ___
 * |  _ \ _ __ ___  ___  ___ _ __ | |_| |/ (_)_ __ ___
 * | |_) | '__/ _ \/ __|/ _ \ '_ \| __| ' /| | '_ ` _ \
 * |  __/| | |  __/\__ \  __/ | | | |_| . \| | | | | | |
 * |_|   |_|  \___||___/\___|_| |_|\__|_|\_\_|_| |_| |_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the MIT License. see <https://opensource.org/licenses/MIT>.
 *
 * @author       PresentKim (debe3721@gmail.com)
 * @link         https://github.com/PresentKim
 * @license      https://opensource.org/licenses/MIT MIT License
 *
 *   (\ /)
 *  ( . .) ♥
 *  c(")(")
 *
 * @noinspection PhpUnused
 */

declare(strict_types=1);

namespace kim\present\cliententityutils;

use Closure;
use LogicException;
use pocketmine\entity\Entity;
use pocketmine\entity\Skin;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\MovePlayerPacket;
use pocketmine\network\mcpe\protocol\PlayerListPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\SetActorDataPacket;
use pocketmine\network\mcpe\protocol\types\AbilitiesData;
use pocketmine\network\mcpe\protocol\types\AbilitiesLayer;
use pocketmine\network\mcpe\protocol\types\command\CommandPermissions;
use pocketmine\network\mcpe\protocol\types\DeviceOS;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\network\mcpe\protocol\types\GameMode;
use pocketmine\network\mcpe\protocol\types\inventory\ContainerIds;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\PlayerListEntry;
use pocketmine\network\mcpe\protocol\types\PlayerPermissions;
use pocketmine\player\Player;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use WeakMap;

/**
 * An entity that only exists on the clients of its viewers: the server sends its packets, the world knows nothing of
 * it. Nothing moves it, hurts it or ticks it; it shows what you set and nothing else.
 *
 * Create one with {@see actor()} (any entity type) or {@see human()} (a player model with a skin), change its
 * metadata, equipment and position, then {@see spawnTo()} the players who should see it. Changes made while spawned
 * are sent to every viewer.
 */
final class ClientEntity{
    /**
     * Ticks a human's player list entry is kept after the spawn. The client loads the skin from the list entry;
     * removing it in the same batch as the spawn left the model with the default skin about half the time.
     */
    public const LIST_ENTRY_TICKS = 20;

    /** Height of a player's eyes above the feet: MovePlayerPacket takes the eye position */
    private const PLAYER_EYE_HEIGHT = 1.62;

    private readonly int $actorId;
    private readonly EntityMetadataCollection $metadata;

    /** @var WeakMap<Player, true> */
    private WeakMap $viewers;

    private Item $head;
    private Item $chest;
    private Item $legs;
    private Item $feet;
    private Item $mainHand;
    private Item $offHand;

    /**
     * @param string        $type entity type ID (EntityIds), ignored for a human
     * @param UuidInterface $uuid player list ID of a human
     */
    private function __construct(
        private readonly string $type,
        private readonly ?Skin $skin,
        private readonly UuidInterface $uuid,
        private Vector3 $position,
        private float $yaw,
        private float $pitch
    ){
        $this->actorId = Entity::nextRuntimeId();
        $this->metadata = new EntityMetadataCollection();
        $this->metadata->setFloat(EntityMetadataProperties::SCALE, 1.0);
        $this->viewers = new WeakMap();
        $this->head = $this->chest = $this->legs = $this->feet = $this->mainHand = $this->offHand = VanillaItems::AIR();
    }

    /**
     * Creates an entity of the given type (an EntityIds constant such as "minecraft:wither_skeleton").
     *
     * @param Vector3 $position position of the feet
     */
    public static function actor(string $type, Vector3 $position, float $yaw = 0.0, float $pitch = 0.0) : self{
        return new self($type, null, Uuid::uuid4(), $position->asVector3(), $yaw, $pitch);
    }

    /**
     * Creates a player model wearing the given skin. Spawning one needs {@see ClientEntities::register()}.
     *
     * @param Vector3 $position position of the feet
     */
    public static function human(Skin $skin, Vector3 $position, float $yaw = 0.0, float $pitch = 0.0) : self{
        return new self("", $skin, Uuid::uuid4(), $position->asVector3(), $yaw, $pitch);
    }

    /** Returns the runtime ID (also the unique ID) the clients know the entity by. */
    public function getActorId() : int{
        return $this->actorId;
    }

    public function isHuman() : bool{
        return $this->skin !== null;
    }

    public function getPosition() : Vector3{
        return $this->position->asVector3();
    }

    public function getYaw() : float{
        return $this->yaw;
    }

    public function getPitch() : float{
        return $this->pitch;
    }

    /**
     * Returns the metadata sent with the spawn. After changing it while the entity is spawned, call
     * {@see sendMetadata()}; the helpers below ({@see setNameTag()} and so on) do that themselves.
     */
    public function getMetadata() : EntityMetadataCollection{
        return $this->metadata;
    }

    /** Sends the metadata to every viewer again, after changing {@see getMetadata()} directly. */
    public function sendMetadata() : void{
        $this->broadcast(fn() : array => [SetActorDataPacket::create($this->actorId, $this->metadata->getAll(), new PropertySyncData([], []), 0)]);
    }

    /** Shows the name tag above the entity, or hides it when $nameTag is empty. */
    public function setNameTag(string $nameTag) : self{
        $this->metadata->setString(EntityMetadataProperties::NAMETAG, $nameTag);
        $this->metadata->setGenericFlag(EntityMetadataFlags::CAN_SHOW_NAMETAG, $nameTag !== "");
        $this->metadata->setGenericFlag(EntityMetadataFlags::ALWAYS_SHOW_NAMETAG, $nameTag !== "");
        $this->sendMetadata();
        return $this;
    }

    public function setScale(float $scale) : self{
        $this->metadata->setFloat(EntityMetadataProperties::SCALE, $scale);
        $this->sendMetadata();
        return $this;
    }

    /** Sets a generic flag (EntityMetadataFlags), such as INVISIBLE, IMMOBILE or SILENT. */
    public function setFlag(int $flag, bool $value = true) : self{
        $this->metadata->setGenericFlag($flag, $value);
        $this->sendMetadata();
        return $this;
    }

    /** Sets the hit box; 0 x 0 makes the entity impossible to hit or interact with. */
    public function setBoundingBox(float $width, float $height) : self{
        $this->metadata->setFloat(EntityMetadataProperties::BOUNDING_BOX_WIDTH, $width);
        $this->metadata->setFloat(EntityMetadataProperties::BOUNDING_BOX_HEIGHT, $height);
        $this->sendMetadata();
        return $this;
    }

    /** Sets the armor and sends it to the viewers if any piece changed. */
    public function setArmor(Item $head, Item $chest, Item $legs, Item $feet) : self{
        if($this->head->equalsExact($head) && $this->chest->equalsExact($chest) && $this->legs->equalsExact($legs) && $this->feet->equalsExact($feet)){
            return $this;
        }
        $this->head = clone $head;
        $this->chest = clone $chest;
        $this->legs = clone $legs;
        $this->feet = clone $feet;
        $this->broadcast(fn(NetworkSession $session) : array => [$this->createArmorPacket($session)]);
        return $this;
    }

    /** Sets the item in the main hand and sends it to the viewers if it changed. */
    public function setMainHand(Item $item) : self{
        if($this->mainHand->equalsExact($item)){
            return $this;
        }
        $this->mainHand = clone $item;
        $this->broadcast(fn(NetworkSession $session) : array => [$this->createHandPacket($session, $this->mainHand, ContainerIds::INVENTORY)]);
        return $this;
    }

    /** Sets the item in the off hand and sends it to the viewers if it changed. */
    public function setOffHand(Item $item) : self{
        if($this->offHand->equalsExact($item)){
            return $this;
        }
        $this->offHand = clone $item;
        $this->broadcast(fn(NetworkSession $session) : array => [$this->createHandPacket($session, $this->offHand, ContainerIds::OFFHAND)]);
        return $this;
    }

    /**
     * Moves the entity and sends the move to the viewers.
     *
     * @param Vector3 $position position of the feet
     */
    public function teleport(Vector3 $position, ?float $yaw = null, ?float $pitch = null) : self{
        $this->position = $position->asVector3();
        $this->yaw = $yaw ?? $this->yaw;
        $this->pitch = $pitch ?? $this->pitch;
        $this->broadcast(fn() : array => [$this->createMovePacket()]);
        return $this;
    }

    /**
     * Shows the entity to the player. A human's player list entry is removed {@see LIST_ENTRY_TICKS} later.
     * Spawning again to a viewer respawns the entity.
     *
     * @throws LogicException for a human if {@see ClientEntities::register()} was not called
     */
    public function spawnTo(Player $player) : void{
        if(!$player->isConnected()){
            return;
        }
        if($this->skin !== null){
            ClientEntities::schedule(function() use ($player) : void{
                if(isset($this->viewers[$player]) && $player->isConnected()){
                    $player->getNetworkSession()->sendDataPacket($this->createListRemovalPacket());
                }
            }, self::LIST_ENTRY_TICKS);
        }
        $session = $player->getNetworkSession();
        if(isset($this->viewers[$player])){
            $session->sendDataPacket(RemoveActorPacket::create($this->actorId));
        }
        foreach($this->createSpawnPackets($session) as $packet){
            $session->sendDataPacket($packet);
        }
        $this->viewers[$player] = true;
    }

    /** Removes the entity from the player's client. */
    public function despawnFrom(Player $player) : void{
        if(!isset($this->viewers[$player])){
            return;
        }
        unset($this->viewers[$player]);
        if($player->isConnected()){
            foreach($this->createDespawnPackets() as $packet){
                $player->getNetworkSession()->sendDataPacket($packet);
            }
        }
    }

    /** Removes the entity from every viewer. */
    public function despawnFromAll() : void{
        foreach($this->getViewers() as $player){
            $this->despawnFrom($player);
        }
    }

    public function isSpawnedTo(Player $player) : bool{
        return isset($this->viewers[$player]);
    }

    /** @return list<Player> */
    public function getViewers() : array{
        $viewers = [];
        foreach($this->viewers as $player => $_){
            $viewers[] = $player;
        }
        return $viewers;
    }

    /**
     * Returns the packets that spawn the entity with its equipment (only the pieces that are not empty), for sending them yourself (along with a
     * ContainerOpenPacket, for example). The entity does not count the receiver as a viewer, and for a human the
     * player list entry stays until you send {@see createListRemovalPacket()}.
     *
     * @return list<ClientboundPacket>
     */
    public function createSpawnPackets(NetworkSession $session) : array{
        $metadata = $this->metadata->getAll();
        if($this->skin === null){
            $packets = [AddActorPacket::create(
                $this->actorId,
                $this->actorId,
                $this->type,
                $this->position,
                null,
                $this->pitch,
                $this->yaw,
                $this->yaw,
                $this->yaw,
                [],
                $metadata,
                new PropertySyncData([], []),
                [],
                null
            )];
        }else{
            $packets = [
                PlayerListPacket::create([PlayerListEntry::createAdditionEntry(
                    $this->uuid,
                    $this->actorId,
                    "",
                    $session->getTypeConverter()->getSkinAdapter()->toSkinData($this->skin)
                )]),
                AddPlayerPacket::create(
                    $this->uuid,
                    "",
                    $this->actorId,
                    "",
                    $this->position,
                    null,
                    $this->pitch,
                    $this->yaw,
                    $this->yaw,
                    $this->wrap($session, $this->mainHand),
                    GameMode::SURVIVAL,
                    $metadata,
                    new PropertySyncData([], []),
                    new AbilitiesData(CommandPermissions::NORMAL, PlayerPermissions::VISITOR, $this->actorId, [
                        new AbilitiesLayer(AbilitiesLayer::LAYER_BASE, array_fill(0, AbilitiesLayer::NUMBER_OF_ABILITIES, false), 0.0, 0.0, 0.0)
                    ]),
                    [],
                    null,
                    "",
                    DeviceOS::UNKNOWN
                )
            ];
        }
        // A new entity has nothing equipped on the client, so empty equipment needs no packet
        if(!$this->head->isNull() || !$this->chest->isNull() || !$this->legs->isNull() || !$this->feet->isNull()){
            $packets[] = $this->createArmorPacket($session);
        }
        if(!$this->mainHand->isNull() && $this->skin === null){ // AddPlayerPacket carries the main hand item
            $packets[] = $this->createHandPacket($session, $this->mainHand, ContainerIds::INVENTORY);
        }
        if(!$this->offHand->isNull()){
            $packets[] = $this->createHandPacket($session, $this->offHand, ContainerIds::OFFHAND);
        }
        return $packets;
    }

    /**
     * Returns the packet that removes a human from the player list, see {@see createSpawnPackets()}.
     */
    public function createListRemovalPacket() : PlayerListPacket{
        return PlayerListPacket::create([PlayerListEntry::createRemovalEntry($this->uuid)]);
    }

    /** @return list<ClientboundPacket> */
    public function createDespawnPackets() : array{
        return [RemoveActorPacket::create($this->actorId)];
    }

    /** @param Closure(NetworkSession) : list<ClientboundPacket> $createPackets called once per viewer */
    private function broadcast(Closure $createPackets) : void{
        foreach($this->viewers as $player => $_){
            if(!$player->isConnected()){
                continue;
            }
            $session = $player->getNetworkSession();
            foreach($createPackets($session) as $packet){
                $session->sendDataPacket($packet);
            }
        }
    }

    private function createMovePacket() : ClientboundPacket{
        if($this->skin !== null){
            return MovePlayerPacket::simple(
                $this->actorId,
                $this->position->add(0, self::PLAYER_EYE_HEIGHT, 0),
                $this->pitch,
                $this->yaw,
                $this->yaw,
                MovePlayerPacket::MODE_TELEPORT,
                false,
                0,
                0
            );
        }
        return MoveActorAbsolutePacket::create($this->actorId, $this->position, $this->pitch, $this->yaw, $this->yaw, MoveActorAbsolutePacket::FLAG_TELEPORT);
    }

    private function createArmorPacket(NetworkSession $session) : MobArmorEquipmentPacket{
        return MobArmorEquipmentPacket::create(
            $this->actorId,
            $this->wrap($session, $this->head),
            $this->wrap($session, $this->chest),
            $this->wrap($session, $this->legs),
            $this->wrap($session, $this->feet),
            new ItemStackWrapper(0, ItemStack::null())
        );
    }

    private function createHandPacket(NetworkSession $session, Item $item, int $windowId) : MobEquipmentPacket{
        return MobEquipmentPacket::create($this->actorId, $this->wrap($session, $item), 0, 0, $windowId);
    }

    /** Items are converted with each session's own type converter, as it can differ per protocol */
    private function wrap(NetworkSession $session, Item $item) : ItemStackWrapper{
        return ItemStackWrapper::legacy($session->getTypeConverter()->coreItemStackToNet($item));
    }
}
