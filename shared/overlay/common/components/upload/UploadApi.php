<?php

declare(strict_types=1);

namespace common\components\upload;

/** Запросы клиники к порталу по отправкам пациентов: POST /clinicapi/uploads, тело {"action": "list|claim|result", …}. Общая проверка формы. */
final class UploadApi
{
    public const PATH = '/clinicapi/uploads';
    public const LIST_LIMIT = 20;
    /** Код причины отказа, по которому пациент может исправить отправку сам: password_required — архив с паролем, пароль не указан или неверный. */
    public const CODES = ['password_required'];

    /** @return string[] ошибки */
    public static function validate($data): array
    {
        if (!is_array($data) || !isset($data['action']) || !is_string($data['action'])) {
            return ['action: ожидается list, claim или result.'];
        }
        $e = [];
        switch ($data['action']) {
            case 'list':
                break;
            case 'claim':
                if (!isset($data['uids']) || !is_array($data['uids']) || $data['uids'] === [] || count($data['uids']) > 100 || array_filter($data['uids'], static fn($u) => !self::uid($u)) !== []) {
                    $e[] = 'uids: от 1 до 100 идентификаторов.';
                }
                break;
            case 'result':
                if (!self::uid($data['uid'] ?? null)) {
                    $e[] = 'uid: идентификатор отправки.';
                }
                if (!isset($data['status']) || !in_array($data['status'], UploadStatus::RESULTS, true)) {
                    $e[] = 'status: ' . implode(', ', UploadStatus::RESULTS) . '.';
                }
                if (isset($data['code']) && $data['code'] !== null && !in_array($data['code'], self::CODES, true)) {
                    $e[] = 'code: ' . implode(', ', self::CODES) . '.';
                }
                if (isset($data['reason']) && $data['reason'] !== null && (!is_string($data['reason']) || mb_strlen($data['reason']) > 300 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $data['reason']) === 1)) {
                    $e[] = 'reason: строка до 300 символов.';
                }
                break;
            default:
                $e[] = 'action: неизвестное действие.';
        }

        return $e;
    }

    public static function uid($u): bool
    {
        return is_string($u) && preg_match('/^[a-f0-9]{32}$/', $u) === 1;
    }
}
