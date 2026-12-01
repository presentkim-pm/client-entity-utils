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
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;

/**
 * Entry point of the library. Call {@see register()} once from your plugin's onEnable() before spawning a
 * {@see ClientEntity::human()}: its player list entry is removed some ticks after the spawn, on the plugin's scheduler.
 */
final class ClientEntities{
    private static ?PluginBase $plugin = null;

    private function __construct(){
        // NOOP
    }

    /** Idempotent: calls after the first are ignored while the plugin that registered first is enabled. */
    public static function register(PluginBase $plugin) : void{
        if(self::isRegistered()){
            return;
        }
        self::$plugin = $plugin;
    }

    public static function isRegistered() : bool{
        return self::$plugin !== null && self::$plugin->isEnabled();
    }

    /**
     * Runs $closure after the given number of ticks.
     *
     * @param Closure() : void $closure
     *
     * @throws LogicException if {@see register()} was not called
     *
     * @internal
     */
    public static function schedule(Closure $closure, int $ticks) : void{
        if(self::$plugin === null || !self::$plugin->isEnabled()){
            throw new LogicException("Call ClientEntities::register() from your plugin's onEnable() first");
        }
        self::$plugin->getScheduler()->scheduleDelayedTask(new ClosureTask($closure), $ticks);
    }
}
