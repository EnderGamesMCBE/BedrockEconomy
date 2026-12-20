<?php

/**
 * MIT License
 *
 * Copyright (c) 2021-2024 cooldogedev
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 *
 * @auto-license
 */

declare(strict_types=1);

namespace cooldogedev\BedrockEconomy;

use cooldogedev\BedrockEconomy\api\BedrockEconomyAPI;
use cooldogedev\BedrockEconomy\database\cache\CacheEntry;
use cooldogedev\BedrockEconomy\database\cache\GlobalCache;
use cooldogedev\BedrockEconomy\database\constant\UpdateMode;
use cooldogedev\BedrockEconomy\database\exception\RecordAlreadyExistsException;
use cooldogedev\BedrockEconomy\database\transaction\TransferTransaction;
use cooldogedev\BedrockEconomy\database\transaction\UpdateTransaction;
use cooldogedev\BedrockEconomy\event\transaction\TransactionSuccessEvent;
use cooldogedev\libSQL\exception\SQLException;
use Generator;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerCreationEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\protocol\SetLocalPlayerAsInitializedPacket;
use pocketmine\player\Player;
use SOFe\AwaitGenerator\Await;

final class EventListener implements Listener
{
    public function __construct(private readonly BedrockEconomy $plugin) {}

    private function handleAddTransaction(UpdateTransaction $transaction): void
    {
        $fetcher = static function (CacheEntry $entry) use ($transaction) {
            $amount = $entry->amount + $transaction->amount;
            $decimals = $entry->decimals + $transaction->decimals;

            if ($decimals >= 100) {
                $amount += 1;
                $decimals -= 100;
            }

            return [$amount, $decimals];
        };

        $online = GlobalCache::ONLINE()->get($transaction->username);
        $top = GlobalCache::TOP()->get($transaction->username);

        if ($top !== null) {
            [$amount, $decimals] = $fetcher($top);
            GlobalCache::TOP()->set($transaction->username, new CacheEntry(
                amount: $amount,
                decimals: $decimals,
                position: $top->position,
            ));

            GlobalCache::TOP()->sort();
        }

        if ($online !== null) {
            [$amount, $decimals] = $fetcher($online);
            GlobalCache::ONLINE()->set($transaction->username, new CacheEntry(
                amount: $amount,
                decimals: $decimals,
                position: GlobalCache::TOP()->get($transaction->username)?->position ?? $online->position,
            ));
        }
    }

    private function handleSubtractTransaction(UpdateTransaction $transaction): void
    {
        $fetcher = static function (CacheEntry $entry) use ($transaction) {
            $amount = $entry->amount - $transaction->amount;
            $decimals = $entry->decimals - $transaction->decimals;

            if ($decimals < 0) {
                $amount -= 1;
                $decimals += 100;
            }

            return [$amount, $decimals];
        };

        $online = GlobalCache::ONLINE()->get($transaction->username);
        $top = GlobalCache::TOP()->get($transaction->username);

        if ($top !== null) {
            [$amount, $decimals] = $fetcher($top);
            GlobalCache::TOP()->set($transaction->username, new CacheEntry(
                amount: $amount,
                decimals: $decimals,
                position: $top->position,
            ));

            GlobalCache::TOP()->sort();
        }

        if ($online !== null) {
            [$amount, $decimals] = $fetcher($online);
            GlobalCache::ONLINE()->set($transaction->username, new CacheEntry(
                amount: $amount,
                decimals: $decimals,
                position: GlobalCache::TOP()->get($transaction->username)?->position ?? $online->position,
            ));
        }
    }

    private function handleSetTransaction(UpdateTransaction $transaction): void
    {
        $online = GlobalCache::ONLINE()->get($transaction->username);
        $top = GlobalCache::TOP()->get($transaction->username);

        if ($top !== null) {
            GlobalCache::TOP()->set($transaction->username, new CacheEntry(
                amount: $transaction->amount,
                decimals: $transaction->decimals,
                position: $top->position,
            ));

            GlobalCache::TOP()->sort();
        }

        if ($online !== null) {
            GlobalCache::ONLINE()->set($transaction->username, new CacheEntry(
                amount: $transaction->amount,
                decimals: $transaction->decimals,
                position: GlobalCache::TOP()->get($transaction->username)?->position ?? $online->position,
            ));
        }
    }

    private function handleTransferTransaction(TransferTransaction $transaction): void
    {
        $this->handleAddTransaction(new UpdateTransaction(
            username: $transaction->target["username"],
            xuid: $transaction->target["xuid"],
            mode: UpdateMode::ADD,
            amount: $transaction->amount,
            decimals: $transaction->decimals,
        ));
        $this->handleSubtractTransaction(new UpdateTransaction(
            username: $transaction->source["username"],
            xuid: $transaction->source["xuid"],
            mode: UpdateMode::SUBTRACT,
            amount: $transaction->amount,
            decimals: $transaction->decimals,
        ));
    }

    public function onDataPacketReceive(DataPacketReceiveEvent $event): void
    {
        $origin = $event->getOrigin();
        $packet = $event->getPacket();

        $player = $origin->getPlayer();

        if (!$player instanceof Player) {
            return;
        }

        if (!$packet instanceof SetLocalPlayerAsInitializedPacket) {
            return;
        }

        if (GlobalCache::ONLINE()->exists($player->getName())) {
            return;
        }

        $event->cancel();
    }

    public function onPlayerCreation(PlayerCreationEvent $event): void
    {
        $networkSession = $event->getNetworkSession();
        $playerInfo = $networkSession->getPlayerInfo();

        if (!$this->plugin->isReady()) {
            $networkSession->disconnect("An error occurred while loading the plugin. Please try again later.");
            return;
        }

        // The account key is the player's UUID, not the XUID: players without Xbox Live (password accounts
        // of EnderAuth, offline mode) have no XUID, and EnderAuth makes the UUID the id of every account.
        $accountKey = $playerInfo->getUuid()->toString();

        Await::f2c(
            function () use ($networkSession, $playerInfo, $accountKey): Generator {
                $api = BedrockEconomyAPI::ASYNC();
                $username = $playerInfo->getUsername();

                // The account is found by its key only: never by name, or a player would take over the row of
                // someone with the same name.
                try {
                    $data = yield from $api->get($accountKey, "");
                } catch (SQLException) {
                    $data = null;
                }

                if ($data === null) {
                    // A row an import or an admin made by name (key = name) is claimed by its player.
                    try {
                        $legacy = yield from $api->get("", $username);
                    } catch (SQLException) {
                        $legacy = null;
                    }

                    if ($legacy !== null && $legacy["xuid"] === $legacy["username"]) {
                        $migrated = yield from $api->migrate("", $username, $accountKey, $username);
                        if ($migrated) {
                            $data = [...$legacy, "xuid" => $accountKey];
                        }
                    }
                }

                if ($data === null) {
                    try {
                        yield from $api->insert($accountKey, $username, $this->plugin->getCurrency()->defaultAmount, $this->plugin->getCurrency()->defaultDecimals);
                        $data = [
                            "xuid" => $accountKey,
                            "username" => $username,
                            "amount" => $this->plugin->getCurrency()->defaultAmount,
                            "decimals" => $this->plugin->getCurrency()->defaultDecimals,
                            "position" => 0,
                        ];
                        $this->plugin->getLogger()->debug("Created account for " . $username . " with balance of " . $data["amount"] . "." . $data["decimals"]);
                    } catch (RecordAlreadyExistsException) {
                        $this->plugin->getLogger()->debug("Account already exists for " . $username . ". Loading...");
                        $data = yield from $api->get($accountKey, "");
                    } catch (SQLException $exception) {
                        $networkSession->disconnect("An error occurred while creating your account. Please try again later.");
                        $this->plugin->getLogger()->error("Failed to create account for " . $username . ": " . $exception->getMessage());
                    }
                }

                if ($data === null) {
                    return;
                }

                if ($data["username"] !== $username) {
                    // keep the name of the account current
                    try {
                        yield from $api->migrate($accountKey, "", $accountKey, $username);
                    } catch (SQLException $exception) {
                        $this->plugin->getLogger()->error("Failed to update the name of " . $username . ": " . $exception->getMessage());
                    }
                }

                GlobalCache::ONLINE()->set($playerInfo->getUsername(), new CacheEntry(
                    amount: $data["amount"],
                    decimals: $data["decimals"],
                    position: $data["position"],
                ));

                if (count(GlobalCache::TOP()->getAll()) < $this->plugin->getConfig()->getNested("cache.rich-rows")) {
                    GlobalCache::TOP()->set($playerInfo->getUsername(), new CacheEntry(
                        amount: $data["amount"],
                        decimals: $data["decimals"],
                        position: $data["position"],
                    ));
                    GlobalCache::TOP()->sort();
                }

                $this->plugin->getLogger()->debug("Loaded account for " . $playerInfo->getUsername() . " with balance of " . $data["amount"] . " and decimals of " . $data["decimals"]);
            }
        );
    }

    public function onPlayerQuit(PlayerQuitEvent $event): void
    {
        $player = $event->getPlayer();
        GlobalCache::ONLINE()->remove($player->getName());
    }

    /**
     * @priority LOWEST
     */
    public function onTransactionSuccess(TransactionSuccessEvent $event): void
    {
        if ($event->transaction instanceof TransferTransaction) {
            $this->handleTransferTransaction($event->transaction);
            return;
        }

        if ($event->transaction instanceof UpdateTransaction) {
            match ($event->transaction->mode) {
                UpdateMode::ADD => $this->handleAddTransaction($event->transaction),
                UpdateMode::SUBTRACT => $this->handleSubtractTransaction($event->transaction),
                UpdateMode::SET => $this->handleSetTransaction($event->transaction),
            };
        }
    }
}
