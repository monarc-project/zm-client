<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

use Phinx\Migration\AbstractMigration;

final class AddScenarioSessionPurpose extends AbstractMigration
{
    public function up(): void
    {
        $this->execute("ALTER TABLE scenario_sessions ADD purpose VARCHAR(30) NOT NULL DEFAULT 'scenario'");
    }

    public function down(): void
    {
        $this->execute("DELETE FROM scenario_sessions WHERE purpose <> 'scenario'");
        $this->execute('ALTER TABLE scenario_sessions DROP purpose');
    }
}
