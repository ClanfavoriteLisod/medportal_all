<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\handout\tpl\Tpl;
use common\components\handout\tpl\TplDoc;
use common\components\mail\MailAccounts;
use common\models\StudyExport;
use common\models\StudyExportDocument;
use common\models\StudyExportItem;
use common\models\User;
use Yii;

/**
 * Письмо получателю выгрузки: ссылка и список исследований. Вид и тексты — документ конструктора «Письмо „Исследования для описания“»
 * (StudyExportMailDoc; модуль «Печать и отправка» → Шаблоны документов; вариант — настройка study_export.mail_doc, язык — study_export.mail_lang),
 * как у остальных писем. Модуль «Печать и отправка» выключен — простое текстовое письмо.
 * Итог пишется в выгрузку (mail_status, mail_error); исключений наружу не бросает.
 */
final class StudyExportMail
{
    public static function send(StudyExport $e): void
    {
        self::deliver($e);
    }

    /**
     * Отправить письмо сейчас. $markFailure = false — неудачу в выгрузку не писать (письмо шага задачи: повторит воркер уведомлений,
     * окончательную неудачу запишет шаблон задачи).
     *
     * @return array{ok:bool,error:?string,fileTransport:bool}
     */
    public static function deliver(StudyExport $e, bool $markFailure = true): array
    {
        $s = Yii::$app->settings;
        $fileTransport = false;
        $account = (string) $s->get('study_export.mail_account') !== '' ? 'study_export.mail_account' : 'notify.mail_account';
        $mark = count(Yii::getLogger()->messages);
        try {
            $sender = MailAccounts::sender('email.sender', $account);
            if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
                throw new \RuntimeException('Не задан корректный адрес отправителя (email.sender).');
            }
            $mailer = MailAccounts::mailer((string) $s->get($account));
            $fileTransport = (bool) ($mailer->useFileTransport ?? false);
            $msg = $mailer->compose();
            $data = self::data($e);
            if (class_exists(Tpl::class) && Tpl::document(StudyExportMailDoc::CODE) !== null) {
                $doc = new TplDoc(Tpl::chosen('study_export.mail_doc', StudyExportMailDoc::CODE), $data);
                $lang = Tpl::CODES[(string) $s->get('study_export.mail_lang')] ?? 'uk-UA';
                $msg->setSubject($doc->title($lang))
                    ->setHtmlBody($doc->renderer($lang, ['embed' => static fn (string $bin, string $mime, string $name): string => $msg->embedContent($bin, ['fileName' => $name, 'contentType' => $mime])])->mail())
                    ->setTextBody($doc->renderer($lang)->text());
            } else {
                $v = $data['vars'];
                $msg->setSubject('Исследования для описания: ' . $v['patient'])->setTextBody(
                    "Пациент: {$v['patient']} (MOID {$v['moid']}), дата рождения {$v['dob']}.\nИсследования ({$v['count']}):\n{$v['studies']}\n\n"
                    . ($v['documents'] !== '' ? "Документы (папка «{$v['docs_folder']}» архива):\n{$v['documents']}\n\n" : '')
                    . "Скачать: {$v['link']}\nАрхив доступен до {$v['until']}." . ($v['comment'] !== '' ? "\n\nКомментарий: {$v['comment']}" : '')
                );
            }
            $ok = $msg->setFrom(MailAccounts::from($sender, $account))->setTo((string) $e->recipient_email)->send();
            if (!$ok) {
                throw new \RuntimeException('Почтовый компонент не принял письмо' . (($why = MailAccounts::logSince($mark)) !== '' ? ': ' . $why : ''));
            }
            $e->updateAttributes(['mail_status' => 'sent', 'mail_error' => null]);

            return ['ok' => true, 'error' => null, 'fileTransport' => $fileTransport];
        } catch (\Throwable $ex) {
            if ($markFailure) {
                $e->updateAttributes(['mail_status' => 'failed', 'mail_error' => mb_strimwidth($ex->getMessage(), 0, 500, '…')]);
            }

            return ['ok' => false, 'error' => $ex->getMessage(), 'fileTransport' => false];
        }
    }

    /** Данные письма для конструктора: подстановки и условия (StudyExportMailDoc::vars/flags). */
    private static function data(StudyExport $e): array
    {
        $p = $e->patient;
        $items = $e->items;
        $until = $e->expires_at ? date('d.m.Y H:i', (int) $e->expires_at) : '';
        $author = (string) (User::findOne($e->created_by)?->getDisplayName() ?? '');
        $docs = implode("\n", array_map(static fn (StudyExportDocument $d): string => '- ' . $d->name, $e->documents));

        return [
            'vars' => [
                'patient' => trim((string) $p->fullname), 'moid' => (string) $p->moid, 'dob' => $p->dob ? date('d.m.Y', strtotime((string) $p->dob)) : '',
                'count' => (string) count($items),
                'studies' => implode("\n", array_map(static fn (StudyExportItem $it): string => '- ' . $it->line(), $items)),
                'link' => (string) $e->link, 'until' => $until, 'size' => sprintf('%.1f МБ', (int) $e->size / 1048576),
                'author' => $author, 'comment' => (string) $e->comment, 'today' => date('d.m.Y'),
                'documents' => $docs, 'docs_folder' => StudyExportArchive::docsFolder(),
            ],
            'flags' => ['comment' => (string) $e->comment !== '', 'until' => $until !== '', 'author' => $author !== '', 'documents' => $docs !== ''],
            'contacts' => ['phones' => [], 'admin' => null],
        ];
    }
}
