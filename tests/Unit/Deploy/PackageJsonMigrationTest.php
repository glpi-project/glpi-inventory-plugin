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

use function Safe\json_encode;

class PackageJsonMigrationTest extends DbTestCase
{
    public function testFixDeployPackagesJsonWithInvalidData(): void
    {
        global $DB;

        $valid_json = '{"jobs":{"checks":[],"actions":[{"cmd":{"exec":"c:\\\\packages\\\\install.cmd"}}],"associatedFiles":[]},"associatedFiles":{}}';
        $inputs = [
            'valid'   => $valid_json,
            'escaped' => addslashes($valid_json),
            'empty'   => '',
            'null'    => null,
            'invalid' => '{not json',
            // not escaped by legacy versions: must not be "fixed" with stripslashes
            'unescaped_backslash' => '{"jobs":{"checks":[],"actions":[{"cmd":{"exec":"c:\\packages\\install.cmd"}}],"associatedFiles":[]},"associatedFiles":{}}',
        ];

        $ids = [];
        foreach ($inputs as $name => $json) {
            $this->assertTrue($DB->insert(
                PluginGlpiinventoryDeployPackage::getTable(),
                [
                    'name'        => 'json migration ' . $name,
                    'entities_id' => 0,
                    'json'        => $json,
                ]
            ));
            $ids[$name] = $DB->insertId();
        }

        require_once(PLUGIN_GLPI_INVENTORY_DIR . '/install/update.php');
        fixDeployPackagesJson(new Migration(PLUGIN_GLPIINVENTORY_VERSION));

        $empty_json = '{"jobs":{"checks":[],"actions":[],"associatedFiles":[]},"associatedFiles":{}}';
        $expected = [
            'valid'   => $valid_json,
            'escaped' => $valid_json,
            'empty'   => $empty_json,
            'null'    => $empty_json,
            'invalid' => $empty_json,
            'unescaped_backslash' => $empty_json,
        ];
        foreach ($expected as $name => $json) {
            $package = new PluginGlpiinventoryDeployPackage();
            $this->assertTrue($package->getFromDB($ids[$name]));
            $this->assertSame($json, $package->fields['json'], $name);
        }
    }

    public function testMigrationDynamicGroupFieldsWithInvalidJson(): void
    {
        require_once(PLUGIN_GLPI_INVENTORY_DIR . '/install/update.php');
        $this->assertSame('[]', migrationDynamicGroupFields('{not json'));
        $this->assertSame('[]', migrationDynamicGroupFields(''));
    }

    public function testMigrateDeployGroupsDynamicDataWithInvalidData(): void
    {
        global $DB;

        $criteria = ['criteria' => [['field' => 5172, 'searchtype' => 'contains', 'value' => 'Windows']]];
        $inputs = [
            'json'       => json_encode($criteria),
            'serialized' => serialize($criteria),
            'invalid'    => '{not json',
            'null'       => null,
        ];

        $ids = [];
        foreach ($inputs as $name => $fields_array) {
            $this->assertTrue($DB->insert(
                PluginGlpiinventoryDeployGroup_Dynamicdata::getTable(),
                ['fields_array' => $fields_array]
            ));
            $ids[$name] = $DB->insertId();
        }

        require_once(PLUGIN_GLPI_INVENTORY_DIR . '/install/update.php');
        migrateDeployGroupsDynamicData(new Migration(PLUGIN_GLPIINVENTORY_VERSION), [5172 => 45]);

        $migrated = json_encode(['criteria' => [['field' => 45, 'searchtype' => 'contains', 'value' => 'Windows']]]);
        $expected = [
            'json'       => $migrated,
            'serialized' => $migrated,
            'invalid'    => '[]',
            'null'       => '[]',
        ];
        foreach ($expected as $name => $fields_array) {
            $dyndata = new PluginGlpiinventoryDeployGroup_Dynamicdata();
            $this->assertTrue($dyndata->getFromDB($ids[$name]));
            $this->assertSame($fields_array, $dyndata->fields['fields_array'], $name);
        }
    }
}
