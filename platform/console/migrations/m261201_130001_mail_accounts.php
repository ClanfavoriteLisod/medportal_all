<?php

use common\components\mail\MailConfig;
use common\models\MailAccount;
use yii\db\Migration;
use yii\db\Query;

/**
 * Почтовые ящики модуля «Почта» (mail_account): SMTP, учётка (пароль зашифрован), адрес отправителя; ящик по умолчанию —
 * компонент mailer приложения, SMS выбирает свой (sms.mail_account). Почта из файла конфигурации переносится один раз:
 * mailer (singleton MailerInterface или компонент) → ящик «main» по умолчанию, smsMailer → ящик «sms»; затем mail.source = db.
 * Разобрать не удалось (DSN особого вида, нет ключа шифрования …) — остаётся mail.source = file, почта работает как раньше.
 * Повторно безопасна.
 */
class m261201_130001_mail_accounts extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%mail_account}}', true) === null) {
            $this->createTable('{{%mail_account}}', [
                'id' => $this->primaryKey(),
                'code' => $this->string(32)->notNull(),
                'title' => $this->string(128)->notNull(),
                'transport' => $this->string(10)->notNull()->defaultValue('smtp'), // smtp | file
                'host' => $this->string(255)->notNull()->defaultValue(''),
                'port' => $this->integer()->notNull()->defaultValue(0),
                'encryption' => $this->string(10)->notNull()->defaultValue('auto'), // auto | ssl | none
                'verify_cert' => $this->boolean()->notNull()->defaultValue(1),
                'username' => $this->string(255)->notNull()->defaultValue(''),
                'password' => $this->text()->null(), // SecretBox
                'from_email' => $this->string(255)->notNull()->defaultValue(''),
                'from_name' => $this->string(128)->notNull()->defaultValue(''),
                'is_default' => $this->boolean()->notNull()->defaultValue(0),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $this->createIndex('ux_mail_account_code', '{{%mail_account}}', 'code', true);
        }
        $this->importFileConfig();
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%mail_account}}', true) !== null) {
            $this->dropTable('{{%mail_account}}');
        }
    }

    private function importFileConfig(): void
    {
        $settings = Yii::$app->settings;
        if (!array_key_exists('mail.source', $settings->definitions())) {
            echo "    настройки mail.source в этом приложении нет (почта не переносится из файла).\n";

            return;
        }
        if ((new Query())->from('{{%setting}}')->where(['name' => 'mail.source'])->exists($this->db)) {
            echo "    mail.source уже задан — почта из файла не переносится.\n";

            return;
        }
        $file = MailConfig::fileDefinitions();
        $main = self::parse(is_array($file['mailer']) ? $file['mailer'] : $file['di']);
        if ($main === null) {
            echo "    ВНИМАНИЕ: настройку почты из файла разобрать не удалось — почта остаётся из файла (mail.source = file). Ящики заведите в backend → Модули → Почта.\n";

            return;
        }
        $tx = $this->db->beginTransaction();
        try {
            $this->account('main', 'Основная почта', $main, trim((string) $settings->get('email.sender')), true);
            $sms = self::parse($file['smsMailer']);
            if ($sms !== null) {
                $this->account('sms', 'Почта для SMS', $sms, trim((string) $settings->get('sms.sender')), false);
                $settings->set('sms.mail_account', 'sms');
            }
            $settings->set('mail.source', 'db');
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            echo '    ВНИМАНИЕ: почта не перенесена (' . $e->getMessage() . "). Остаётся из файла (mail.source = file).\n";

            return;
        }
        echo '    почта из файла перенесена в ящики модуля «Почта»' . ($sms !== null ? ' (main и sms)' : ' (main)')
            . "; секции mailer/smsMailer и singleton MailerInterface можно удалить из файла конфигурации.\n";
    }

    private function account(string $code, string $title, array $data, string $from, bool $default): void
    {
        if (MailAccount::find()->where(['code' => $code])->exists()) {
            return;
        }
        $a = new MailAccount($data + ['code' => $code, 'title' => $title, 'is_default' => $default ? 1 : 0]);
        $a->from_email = filter_var($from, FILTER_VALIDATE_EMAIL) ? $from : '';
        $a->save(false);
    }

    /**
     * Определение почтового компонента из файла → поля ящика; null — не разобрать.
     *
     * @param mixed $def
     */
    private static function parse($def): ?array
    {
        if (!is_array($def)) {
            return null;
        }
        $transport = $def['transport'] ?? null;
        if (!empty($def['useFileTransport']) || $transport === null) {
            return ['transport' => MailAccount::TRANSPORT_FILE];
        }
        if (is_array($transport) && isset($transport['dsn'])) {
            $transport = (string) $transport['dsn'];
        }
        if (is_string($transport)) {
            $u = parse_url($transport);
            if ($u === false || !isset($u['scheme'], $u['host'])) {
                return null;
            }
            parse_str((string) ($u['query'] ?? ''), $options);
            $transport = [
                'scheme' => $u['scheme'], 'host' => $u['host'], 'port' => $u['port'] ?? null,
                'username' => isset($u['user']) ? urldecode($u['user']) : '', 'password' => isset($u['pass']) ? urldecode($u['pass']) : '',
                'options' => $options,
            ];
        }
        if (!is_array($transport) || !in_array($transport['scheme'] ?? '', ['smtp', 'smtps'], true) || ($transport['host'] ?? '') === '') {
            return null;
        }
        $options = (array) ($transport['options'] ?? []);
        $autoTls = $options['auto_tls'] ?? true;

        return [
            'transport' => MailAccount::TRANSPORT_SMTP,
            'host' => (string) $transport['host'],
            'port' => (int) ($transport['port'] ?? 0),
            'encryption' => $transport['scheme'] === 'smtps' ? 'ssl' : (filter_var($autoTls, FILTER_VALIDATE_BOOLEAN) ? 'auto' : 'none'),
            'verify_cert' => filter_var($options['verify_peer'] ?? true, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
            'username' => (string) ($transport['username'] ?? ''),
            'newPassword' => (string) ($transport['password'] ?? ''),
        ];
    }
}
