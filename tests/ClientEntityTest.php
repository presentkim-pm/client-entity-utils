<?php

declare(strict_types=1);

namespace kim\present\cliententityutils\tests;

use kim\present\cliententityutils\ClientEntity;
use LogicException;
use pocketmine\entity\Skin;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\NetworkSession;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\AddPlayerPacket;
use pocketmine\network\mcpe\protocol\ClientboundPacket;
use pocketmine\network\mcpe\protocol\MobEquipmentPacket;
use pocketmine\network\mcpe\protocol\MoveActorAbsolutePacket;
use pocketmine\network\mcpe\protocol\PlayerListPacket;
use pocketmine\network\mcpe\protocol\RemoveActorPacket;
use pocketmine\network\mcpe\protocol\SetActorDataPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\player\Player;
use PHPUnit\Framework\TestCase;

final class ClientEntityTest extends TestCase{
    /** @var list<ClientboundPacket> */
    private array $sent = [];

    private function player() : Player{
        $session = self::createStub(NetworkSession::class);
        $session->method("sendDataPacket")->willReturnCallback(function(ClientboundPacket $packet) : bool{
            $this->sent[] = $packet;
            return true;
        });
        $session->method("getTypeConverter")->willReturn(TypeConverter::getInstance());
        $player = self::createStub(TestPlayer::class);
        $player->method("isConnected")->willReturn(true);
        $player->method("getNetworkSession")->willReturn($session);
        return $player;
    }

    /** @return list<class-string> */
    private function sentClasses() : array{
        return array_map(static fn(ClientboundPacket $p) : string => $p::class, $this->sent);
    }

    public function testActorSpawnSendsEntityAndEquipment() : void{
        $entity = ClientEntity::actor(EntityIds::WITHER_SKELETON, new Vector3(1, 2, 3));
        $player = $this->player();
        $entity->spawnTo($player);
        self::assertSame([AddActorPacket::class], $this->sentClasses(), "no equipment packets while nothing is equipped");
        self::assertTrue($entity->isSpawnedTo($player));
        self::assertSame([$player], $entity->getViewers());
    }

    public function testChangesAreSentToViewersOnly() : void{
        $entity = ClientEntity::actor(EntityIds::ARMOR_STAND, new Vector3(0, 0, 0));
        $entity->setNameTag("hidden");
        self::assertSame([], $this->sent);

        $entity->spawnTo($this->player());
        $this->sent = [];
        $entity->setScale(0.5);
        $entity->teleport(new Vector3(1, 1, 1), 90.0);
        self::assertSame([SetActorDataPacket::class, MoveActorAbsolutePacket::class], $this->sentClasses());
    }

    public function testUnchangedEquipmentIsNotSent() : void{
        $entity = ClientEntity::actor(EntityIds::ZOMBIE, new Vector3(0, 0, 0));
        $entity->spawnTo($this->player());
        $this->sent = [];
        $entity->setMainHand(VanillaItems::AIR());
        $entity->setArmor(VanillaItems::AIR(), VanillaItems::AIR(), VanillaItems::AIR(), VanillaItems::AIR());
        self::assertSame([], $this->sent);
        $entity->setOffHand(VanillaItems::AIR());
        self::assertSame([], $this->sent);
    }

    public function testDespawn() : void{
        $entity = ClientEntity::actor(EntityIds::ZOMBIE, new Vector3(0, 0, 0));
        $player = $this->player();
        $entity->spawnTo($player);
        $this->sent = [];
        $entity->despawnFromAll();
        self::assertSame([RemoveActorPacket::class], $this->sentClasses());
        self::assertFalse($entity->isSpawnedTo($player));
        $entity->despawnFrom($player);
        $entity->setMainHand(VanillaItems::STICK());
        self::assertCount(1, $this->sent, "nothing is sent once there is no viewer");
    }

    public function testHumanSpawnPacketsCarryTheListEntry() : void{
        $skin = new Skin("Standard_Custom", str_repeat("\x00", 64 * 32 * 4));
        $entity = ClientEntity::human($skin, new Vector3(0, 0, 0));
        $session = $this->player()->getNetworkSession();
        $classes = array_map(static fn(ClientboundPacket $p) : string => $p::class, $entity->createSpawnPackets($session));
        self::assertSame([PlayerListPacket::class, AddPlayerPacket::class], $classes);
    }

    public function testHumanSpawnNeedsRegistration() : void{
        $skin = new Skin("Standard_Custom", str_repeat("\x00", 64 * 32 * 4));
        $entity = ClientEntity::human($skin, new Vector3(0, 0, 0));
        $this->expectException(LogicException::class);
        $entity->spawnTo($this->player());
    }
}
