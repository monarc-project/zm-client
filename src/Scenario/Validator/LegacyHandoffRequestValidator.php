<?php declare(strict_types=1);
/**
 * @link      https://github.com/monarc-project for the canonical source repository
 * @copyright Copyright (c) 2016-2026 Luxembourg House of Cybersecurity LHC.lu - Licensed under GNU Affero GPL v3
 * @license   MONARC is licensed under GNU Affero General Public License version 3
 */

namespace Monarc\FrontOffice\Scenario\Validator;

/**
 * Validates the narrow FrontOffice bridge request contract before controller
 * data reaches the Scenario service. Values are deliberately not normalised.
 */
final class LegacyHandoffRequestValidator
{
    public static function issue(array $data, string $returnPath = '/scenario/frontoffice'): void
    {
        if (!isset($data['anrId'], $data['nonce'], $data['returnPath'])
            || array_diff(array_keys($data), ['anrId', 'nonce', 'returnPath']) !== []
            || !is_int($data['anrId']) || $data['anrId'] < 1
            || !is_string($data['nonce']) || strlen($data['nonce']) < 16 || strlen($data['nonce']) > 256
            || !is_string($data['returnPath'])
            || $data['returnPath'] !== $returnPath
        ) {
            throw new \InvalidArgumentException('Invalid Scenario handoff');
        }
    }

    public static function consume(array $data, string $audience = 'scenario-ui'): void
    {
        if (!isset($data['code'], $data['nonce'], $data['audience'])
            || !is_string($data['code']) || strlen($data['code']) !== 64 || !ctype_xdigit($data['code'])
            || !is_string($data['nonce']) || strlen($data['nonce']) < 16 || strlen($data['nonce']) > 256
            || $data['audience'] !== $audience) {
            throw new \InvalidArgumentException('Invalid Scenario handoff');
        }
    }

    public static function session(array $data): void
    {
        if (!isset($data['session'])
            || !is_string($data['session'])
            || strlen($data['session']) !== 64
            || !ctype_xdigit($data['session'])
        ) {
            throw new \InvalidArgumentException('Invalid Scenario handoff');
        }
    }
}
