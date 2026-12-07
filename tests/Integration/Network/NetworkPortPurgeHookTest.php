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

use Glpi\Tests\DbTestCase;

class NetworkPortPurgeHookTest extends DbTestCase
{
    private function createPort(string $itemtype, int $items_id, string $name = ''): int
    {
        return $this->createItem(NetworkPort::class, [
            'itemtype'           => $itemtype,
            'items_id'           => $items_id,
            'name'               => $name,
            'entities_id'        => 0,
            'instantiation_type' => 'NetworkPortEthernet',
        ])->getID();
    }

    private function createHub(string $name): int
    {
        return $this->createItem(Unmanaged::class, [
            'name'        => $name,
            'hub'         => 1,
            'entities_id' => 0,
        ])->getID();
    }

    /**
     * Inserts a link without the core uniqueness check, to reproduce ports wired several times
     */
    private function insertLink(int $ports_id_1, int $ports_id_2): int
    {
        global $DB;

        $DB->insert(NetworkPort_NetworkPort::getTable(), [
            'networkports_id_1' => $ports_id_1,
            'networkports_id_2' => $ports_id_2,
        ]);
        return $DB->insertId();
    }

    public function testPurgeLinkOfPortWiredToSeveralHubs(): void
    {
        $computer = $this->createItem(Computer::class, ['name' => 'computer', 'entities_id' => 0]);
        $computer_port = $this->createPort(Computer::class, $computer->getID());

        $hubs_ports = [];
        foreach (['hub1', 'hub2', 'hub3'] as $hub_name) {
            $hubs_ports[$hub_name] = $this->createPort(Unmanaged::class, $this->createHub($hub_name));
        }

        $link_id = $this->insertLink($computer_port, $hubs_ports['hub1']);
        $this->insertLink($computer_port, $hubs_ports['hub2']);
        $this->insertLink($computer_port, $hubs_ports['hub3']);

        $this->assertTrue((new NetworkPort_NetworkPort())->delete(['id' => $link_id], true));

        $this->assertFalse((new NetworkPort_NetworkPort())->getFromDB($link_id));
        $this->assertSame(2, countElementsInTable(NetworkPort_NetworkPort::getTable(), [
            'networkports_id_1' => $computer_port,
        ]));
    }

    public function testPurgeLinkNextToHubWithAmbiguousSwitchPort(): void
    {
        $hub_id = $this->createHub('hub');
        $hub_link_port = $this->createPort(Unmanaged::class, $hub_id, 'Link');
        $hub_port = $this->createPort(Unmanaged::class, $hub_id);

        $switch = $this->createItem(NetworkEquipment::class, ['name' => 'switch', 'entities_id' => 0]);
        $computer_a = $this->createItem(Computer::class, ['name' => 'computer a', 'entities_id' => 0]);
        $computer_b = $this->createItem(Computer::class, ['name' => 'computer b', 'entities_id' => 0]);
        $computer_a_port = $this->createPort(Computer::class, $computer_a->getID());
        $computer_b_port = $this->createPort(Computer::class, $computer_b->getID());

        // The hub "Link" port is wired to two switch ports, so its contact is ambiguous
        $this->insertLink($this->createPort(NetworkEquipment::class, $switch->getID()), $hub_link_port);
        $this->insertLink($this->createPort(NetworkEquipment::class, $switch->getID()), $hub_link_port);
        $this->insertLink($computer_a_port, $hub_port);
        $link_id = $this->insertLink($computer_a_port, $computer_b_port);

        $this->assertTrue((new NetworkPort_NetworkPort())->delete(['id' => $link_id], true));

        $this->assertSame(0, countElementsInTable(NetworkPort_NetworkPort::getTable(), [
            'OR' => [
                'networkports_id_1' => 0,
                'networkports_id_2' => 0,
            ],
        ]));
        $this->assertSame(1, countElementsInTable(NetworkPort_NetworkPort::getTable(), [
            'networkports_id_1' => $computer_a_port,
            'networkports_id_2' => $hub_port,
        ]));
    }
}
