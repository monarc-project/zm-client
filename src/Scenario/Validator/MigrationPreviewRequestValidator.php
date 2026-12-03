<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Validator;

/** Validates only the typed, bounded preview scope; source/client/actor are derived from authorised context. */
final class MigrationPreviewRequestValidator
{
    public static function validate(array $data): array
    {
        if (array_keys($data) !== ['fingerprint', 'scope'] && array_keys($data) !== ['scope', 'fingerprint']) {
            throw new \InvalidArgumentException('Only fingerprint and scope are accepted.');
        }
        if (!is_string($data['fingerprint']) || strlen($data['fingerprint']) !== 64 || !ctype_xdigit($data['fingerprint'])
            || !is_array($data['scope'])) {
            throw new \InvalidArgumentException('Invalid source fingerprint or scope.');
        }
        $scope = $data['scope'];
        if (array_diff(array_keys($scope), ['assetKeys', 'excludedRiskKeys', 'kind', 'evaluation'])
            || !isset($scope['assetKeys'], $scope['excludedRiskKeys'], $scope['kind'], $scope['evaluation'])
            || !in_array($scope['kind'], ['all', 'information', 'operational'], true)
            || !in_array($scope['evaluation'], ['all', 'evaluated', 'unevaluated'], true)) {
            throw new \InvalidArgumentException('Invalid preview scope.');
        }
        foreach (['assetKeys' => 2000, 'excludedRiskKeys' => 10000] as $field => $limit) {
            if (!is_array($scope[$field]) || !array_is_list($scope[$field]) || count($scope[$field]) > $limit) {
                throw new \InvalidArgumentException('The selected scope exceeds preview limits.');
            }
            foreach ($scope[$field] as $key) {
                if (!is_string($key) || $key === '' || strlen($key) > 80) {
                    throw new \InvalidArgumentException('Invalid source reference.');
                }
            }
            $scope[$field] = array_values(array_unique($scope[$field]));
        }

        return ['fingerprint' => $data['fingerprint'], 'scope' => $scope];
    }
}
