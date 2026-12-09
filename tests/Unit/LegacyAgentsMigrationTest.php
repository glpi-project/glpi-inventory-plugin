<?php

/**
 * ---------------------------------------------------------------------
 * GLPI Inventory Plugin
 * @basedon   FusionInventory for GLPI
 * @copyright 2021-2026 Teclib' and contributors.
 * @copyright 2010-2021 by the FusionInventory Development Team.
 *
 * http://glpi-project.org
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI Inventory Plugin.
 *
 * GLPI Inventory Plugin is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * GLPI Inventory Plugin is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with GLPI Inventory Plugin. If not, see <https://www.gnu.org/licenses/>.
 * ---------------------------------------------------------------------
 */

use Glpi\Message\MessageType;
use Glpi\Progress\AbstractProgressIndicator;
use Glpi\Tests\DbTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class LegacyAgentsMigrationTest extends DbTestCase
{
    public function testMigrateLegacyAgents(): void
    {
        require_once(PLUGIN_GLPI_INVENTORY_DIR . '/install/update.native.php');

        $existing_agent = $this->createItem(
            Agent::class,
            [
                'name'          => 'existing agent',
                'deviceid'      => 'existing-device',
                'agenttypes_id' => 0,
                'itemtype'      => Computer::class,
                'items_id'      => 0,
            ]
        );
        $existing_id = $existing_agent->getID();

        // Legacy IDs must not match core agents IDs, except the one of the agent migrated just after
        // the existing core agent is reused: its references must not be remapped twice.
        $reusing_id    = $existing_id + 100000;
        $colliding_id  = $existing_id;
        $duplicated_id = $existing_id + 100001;
        $invalid_id    = $existing_id + 100002;
        $stale_id      = $existing_id + 100003;

        $legacy_agent = static fn(int $id, ?string $device_id): array => [
            'id'           => $id,
            'name'         => 'legacy agent ' . $id,
            'entities_id'  => 0,
            'device_id'    => $device_id,
            'computers_id' => 0,
            'senddico'     => 0,
            'agent_port'   => '62354',
        ];
        $legacy_agents = [
            $legacy_agent($reusing_id, 'existing-device'),
            $legacy_agent($colliding_id, 'new-device'),
            $legacy_agent($duplicated_id, 'new-device'),
            $legacy_agent($invalid_id, ''),
        ];

        $taskjobstates = [];
        foreach ([$reusing_id, $colliding_id, $duplicated_id, $invalid_id, $stale_id] as $agents_id) {
            $taskjobstates[$agents_id] = $this->createItem(
                PluginGlpiinventoryTaskjobstate::class,
                [
                    'plugin_glpiinventory_taskjobs_id' => 0,
                    'itemtype'                         => Computer::class,
                    'items_id'                         => 0,
                    'agents_id'                        => $agents_id,
                ]
            )->getID();
        }

        $agentmodule = new PluginGlpiinventoryAgentmodule();
        $this->assertTrue($agentmodule->getFromDBByCrit(['modulename' => 'InventoryComputerESX']));
        $this->updateItem(
            PluginGlpiinventoryAgentmodule::class,
            $agentmodule->getID(),
            [
                'exceptions' => exportArrayToDB(array_map(
                    'strval',
                    [$reusing_id, $colliding_id, $duplicated_id, $invalid_id, $stale_id]
                )),
            ]
        );

        $progress_indicator = new class extends AbstractProgressIndicator {
            /** @var array<int, string> */
            public array $warnings = [];

            public function addMessage(MessageType $type, string $message): void
            {
                if ($type === MessageType::Warning) {
                    $this->warnings[] = $message;
                }
            }

            protected function update(): void {}
        };

        $mapping = pluginGlpiinventoryMigrateLegacyAgents(
            new Migration(PLUGIN_GLPIINVENTORY_VERSION, $progress_indicator),
            $legacy_agents
        );

        // Existing core agent is reused, duplicated legacy agents are migrated to the same core agent
        $new_agent = new Agent();
        $this->assertTrue($new_agent->getFromDBByCrit(['deviceid' => 'new-device']));
        $new_id = $new_agent->getID();
        $this->assertNotSame($existing_id, $new_id);
        $this->assertSame(
            [
                $reusing_id    => $existing_id,
                $colliding_id  => $new_id,
                $duplicated_id => $new_id,
            ],
            $mapping
        );
        $this->assertSame(1, countElementsInTable(Agent::getTable(), ['deviceid' => 'existing-device']));
        $this->assertSame(1, countElementsInTable(Agent::getTable(), ['deviceid' => 'new-device']));

        // Agent that cannot be migrated is reported
        $this->hasSessionMessages(ERROR, [__s('"deviceid" is mandatory!')]);
        $this->assertSame(
            [
                sprintf(
                    'GlpiInventory - Unable to migrate agent ID %d (device ID ""), references to it will be reset.',
                    $invalid_id
                ),
            ],
            $progress_indicator->warnings
        );

        // References are remapped once, references to the agent that cannot be migrated
        // or that is missing from the legacy table are reset
        $expected_agents_ids = [
            $reusing_id    => $existing_id,
            $colliding_id  => $new_id,
            $duplicated_id => $new_id,
            $invalid_id    => 0,
            $stale_id      => 0,
        ];
        foreach ($expected_agents_ids as $legacy_id => $expected_agents_id) {
            $taskjobstate = new PluginGlpiinventoryTaskjobstate();
            $this->assertTrue($taskjobstate->getFromDB($taskjobstates[$legacy_id]));
            $this->assertSame($expected_agents_id, $taskjobstate->fields['agents_id'], "legacy agent $legacy_id");
        }

        // Modules exceptions are remapped to unique core agents IDs, as strings
        $this->assertTrue($agentmodule->getFromDB($agentmodule->getID()));
        $this->assertSame(
            exportArrayToDB([(string) $existing_id, (string) $new_id]),
            $agentmodule->fields['exceptions']
        );
    }

    public static function taskjobItemsProvider(): iterable
    {
        $items = [
            ['PluginGlpiinventoryAgent' => 1],
            ['PluginFusioninventoryAgent' => 2],
            ['PluginGlpiinventoryAgent' => 3],
            ['PluginFusioninventoryDeployPackage' => 4],
            ['Computer' => 5],
        ];

        // legacy agents 1 and 2 have the same device ID, legacy agent 3 cannot be migrated
        yield 'legacy agents migrated by the current run' => [
            'items'                  => $items,
            'agents_mapping'         => [1 => 10, 2 => 10],
            'legacy_agents_migrated' => true,
            'expected'               => [
                ['Agent' => 10],
                ['PluginGlpiinventoryDeployPackage' => 4],
                ['Computer' => 5],
            ],
        ];

        // legacy agents table does not exist anymore, IDs cannot be mapped
        yield 'legacy agents not migrated by the current run' => [
            'items'                  => $items,
            'agents_mapping'         => [],
            'legacy_agents_migrated' => false,
            'expected'               => [
                ['Agent' => 1],
                ['Agent' => 2],
                ['Agent' => 3],
                ['PluginGlpiinventoryDeployPackage' => 4],
                ['Computer' => 5],
            ],
        ];
    }

    /**
     * @param array<int, array<string, int>> $items
     * @param array<int, int>                $agents_mapping
     * @param array<int, array<string, int>> $expected
     */
    #[DataProvider('taskjobItemsProvider')]
    public function testMigrateTaskjobItems(
        array $items,
        array $agents_mapping,
        bool $legacy_agents_migrated,
        array $expected
    ): void {
        require_once(PLUGIN_GLPI_INVENTORY_DIR . '/install/update.native.php');

        $this->assertSame(
            $expected,
            pluginGlpiinventoryMigrateTaskjobItems($items, $agents_mapping, $legacy_agents_migrated)
        );
    }
}
