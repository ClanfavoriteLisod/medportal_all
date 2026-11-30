<?php

declare(strict_types=1);

namespace common\components\sync;

use Yii;
use yii\db\Exception as DbException;

/** Одноразовые номера запросов клиники: повторить перехваченный подписанный запрос нельзя. Старше удвоенного окна подписи — удаляются. */
final class NonceStore
{
    /** @return bool true — номер новый и занят; false — уже использовался */
    public static function consume(string $nonce, int $now): bool
    {
        $db = Yii::$app->db;
        try {
            $db->createCommand()->insert('{{%api_nonce}}', ['nonce' => $nonce, 'created_at' => $now])->execute();
        } catch (DbException $e) {
            if (str_contains($e->getMessage(), 'Duplicate entry') || (($e->errorInfo[0] ?? '') === '23000')) {
                return false;
            }
            throw $e;
        }
        if (random_int(1, 50) === 1) {
            $db->createCommand()->delete('{{%api_nonce}}', ['<', 'created_at', $now - 2 * ClinicSignature::WINDOW_SEC])->execute();
        }

        return true;
    }
}
