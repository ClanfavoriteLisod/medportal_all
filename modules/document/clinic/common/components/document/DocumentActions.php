<?php

declare(strict_types=1);

namespace common\components\document;

use common\components\action\ActionException;
use common\components\pacs\StudyDecision;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PortalServer;
use Yii;

/**
 * Действия мед.администратора с документами пациента: загрузка (в том числе несколько файлов и «объединить фото в один PDF»),
 * публикация, повторная выгрузка в хмару, удаление, привязка к исследованию. Общий код страницы кабинета (DocumentController)
 * и API (/api/v1). Работа с файлами и версиями — в DocumentService; здесь — выбор сообщений и проверки. Отказ — ActionException.
 */
final class DocumentActions
{
    /**
     * Загрузить документы: тип, дата и комментарий общие, каждый файл — отдельным документом (при merge все фото JPG/PNG — одним PDF).
     *
     * @param array<int,array{tmp:string,name:string,error:int}> $files выбранные файлы (error — UPLOAD_ERR_*)
     * @param array{doc_type:string,doc_date:string,comment:string} $meta
     * @param string $iuid исследование, к которому сразу прикрепить (пусто — не прикреплять)
     * @return array{ok:int,errors:string[],last:?PatientDocument,message:string,level:string} message и level — готовый итог для показа
     */
    public static function upload(Patient $patient, array $files, array $meta, string $iuid, bool $merge, ?bool $publish, int $userId): array
    {
        if ($iuid !== '') {
            self::assertStudy($patient, $iuid); // файлы сразу прикрепляются к этому исследованию
        }
        $gateNote = '';
        if (($publish ?? (bool) Yii::$app->settings->get('document.publish_on_upload')) && ($stop = \common\components\cabinet\CabinetAuto::gate($patient)) !== null) {
            $publish = false; // загрузить можно, показать пациенту — нет, пока сотрудник не ответил про кабинет
            $gateNote = ' ' . Yii::t('medadmin', 'Пациенту не показано: {reason}', ['reason' => $stop]);
        }
        $svc = new DocumentService();
        $picked = count($files);
        $ok = 0;
        $errors = [];
        $last = null;
        if ($merge) {
            $imgs = array_values(array_filter($files, static fn (array $f) => $f['error'] === UPLOAD_ERR_OK && in_array(DocumentFile::detect((string) file_get_contents($f['tmp'], false, null, 0, 16)), ['image/jpeg', 'image/png'], true)));
            if (count($imgs) >= 2) {
                $files = array_values(array_filter($files, static fn (array $f) => !in_array($f, $imgs, true)));
                try {
                    $doc = $svc->createMerged($patient, $meta, array_map(static fn (array $f) => [$f['tmp'], $f['name']], $imgs), $userId, $publish);
                    if ($iuid !== '') {
                        $svc->attach($doc, $iuid, $userId);
                    }
                    $last = $doc;
                    $ok++;
                } catch (DocumentException $e) {
                    $errors[] = Yii::t('medadmin', 'объединение фото: {error}', ['error' => $e->getMessage()]);
                }
            }
        }
        foreach ($files as $file) {
            try {
                if ($file['error'] !== UPLOAD_ERR_OK) {
                    throw new DocumentException(in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? Yii::t('medadmin', 'файл больше, чем разрешено настройками PHP (upload_max_filesize / post_max_size)') : Yii::t('medadmin', 'файл не загружен'));
                }
                $doc = $svc->create($patient, $meta, $file['tmp'], $file['name'], $userId, $publish);
                if ($iuid !== '') {
                    $svc->attach($doc, $iuid, $userId);
                }
                $last = $doc;
                $ok++;
            } catch (DocumentException $e) {
                $errors[] = Yii::t('medadmin', '«{name}»: {error}', ['name' => $file['name'], 'error' => $e->getMessage()]);
            }
        }
        if ($picked === 0) {
            $errors[] = Yii::t('medadmin', 'Выберите файл (можно несколько).');
        }
        if ($ok > 0) {
            $message = ($ok === 1 ? Yii::t('medadmin', 'Документ загружен') : Yii::t('medadmin', 'Загружено документов: {count}', ['count' => $ok])) . ($iuid !== '' ? ' ' . Yii::t('medadmin', 'и прикреплён к исследованию') : '') . self::cloudNote($last) . '.' . ($errors !== [] ? ' ' . Yii::t('medadmin', 'Не загружено: {errors}', ['errors' => implode('; ', $errors)]) : '');
            $message .= $gateNote;
            if ($last !== null && (bool) $last->published) {
                $message = \common\components\cabinet\CabinetAuto::append($message, $patient, $userId); // кабинет создаётся сам при публикации
            }
        } else {
            $message = implode('; ', $errors);
        }

        return ['ok' => $ok, 'errors' => $errors, 'last' => $last, 'message' => $message, 'level' => $ok > 0 ? 'success' : 'danger'];
    }

    /** Заменить файл документа новой версией (прежняя остаётся в истории). */
    public static function replace(PatientDocument $doc, ?array $file, int $userId): string
    {
        if ($file === null || $file['error'] !== UPLOAD_ERR_OK) {
            throw new ActionException(Yii::t('medadmin', 'Выберите файл.'), 422);
        }
        try {
            (new DocumentService())->replace($doc, $file['tmp'], $file['name'], $userId);
        } catch (DocumentException $e) {
            throw new ActionException($e->getMessage(), 422);
        }

        return Yii::t('medadmin', 'Файл заменён (версия {version}), предыдущая версия осталась в истории', ['version' => $doc->version]) . self::cloudNote($doc) . '.';
    }

    /** Показать пациенту; если облачной копии нет (портал был недоступен) — выгрузить и передать заново. */
    public static function publish(PatientDocument $doc): string
    {
        $patient = Patient::findOne($doc->patient_id);
        $handler = DocumentSources::for($doc);
        if (!(bool) $doc->published && $handler !== null && ($why = $handler->publishDenied($doc)) !== null) {
            throw new ActionException($why, 409);
        }
        if (!(bool) $doc->published && $patient !== null && ($stop = \common\components\cabinet\CabinetAuto::gate($patient)) !== null) {
            throw new ActionException($stop, 409);
        }
        $svc = new DocumentService();
        if ((bool) $doc->published) {
            $err = $svc->cloud()->sync($doc, true);
        } else {
            $svc->setPublished($doc, true);
            $err = null;
            $doc->refresh();
            $handler?->afterManualPublish($doc, true);
        }
        if (PortalServer::current() === null) {
            throw new ActionException(Yii::t('medadmin', 'Портал не настроен: backend → Система → Портал пациента. Документ сохранён, но пациенту он не виден.'));
        }
        if ($err !== null || !$doc->cloudCurrent()) {
            throw new ActionException(Yii::t('medadmin', 'Не удалось выгрузить файл в хранилище{error}. Документ сохранён, повторите позже.', ['error' => $err !== null ? ': ' . $err : '']), 502);
        }

        $msg = Yii::t('medadmin', 'Документ опубликован: пациент увидит его после передачи на портал.');

        return $patient !== null ? \common\components\cabinet\CabinetAuto::append($msg, $patient, (int) Yii::$app->user->id) : $msg;
    }

    /** Выгрузить копию для пациента заново: если хранилище сменили или объект пропал. Оригинал берётся с сервера клиники. */
    public static function reupload(PatientDocument $doc): string
    {
        $err = (new DocumentService())->cloud()->reuploadCloud($doc);
        $doc->refresh();
        if (PortalServer::current() === null) {
            throw new ActionException(Yii::t('medadmin', 'Портал не настроен: копия в облако не выгружается.'));
        }
        if ($err !== null || !$doc->cloudCurrent()) {
            throw new ActionException(Yii::t('medadmin', 'Не удалось выгрузить файл в хранилище{error}.', ['error' => $err !== null ? ': ' . $err : ($doc->published ? '' : ' ' . Yii::t('medadmin', '(документ скрыт от пациента — сначала опубликуйте)'))]), 502);
        }

        return Yii::t('medadmin', 'Файл выгружен заново, пациент получит новую ссылку после передачи на портал.');
    }

    /** Скрыть документ от пациента. */
    public static function hide(PatientDocument $doc): string
    {
        $was = (bool) $doc->published;
        (new DocumentService())->setPublished($doc, false);
        if ($was) {
            DocumentSources::for($doc)?->afterManualPublish($doc, false);
        }

        return Yii::t('medadmin', 'Документ скрыт от пациента.');
    }

    /** Удалить документ: пациент его больше не видит, файлы на сервере клиники убираются через document.keep_deleted_days. */
    public static function delete(PatientDocument $doc, int $userId): string
    {
        (new DocumentService())->delete($doc, $userId);

        return Yii::t('medadmin', 'Документ удалён. Пациент его больше не видит; файлы на сервере клиники будут убраны через {days} дн.', ['days' => (int) Yii::$app->settings->get('document.keep_deleted_days')]);
    }

    /**
     * Содержимое файла документа (текущая или прежняя версия): оригинал на сервере клиники, внешний источник (собирается сейчас) или облачная копия.
     *
     * @return array{0: string|null, 1: string|null, 2: string, 3: string} [путь, содержимое, имя, mime] — одно из первых двух
     * @throws ActionException 404 / 503
     */
    public static function file(PatientDocument $doc, PatientDocument|\common\models\PatientDocumentVersion $item): array
    {
        if (($h = DocumentSources::for($doc)) !== null) {
            if ($item !== $doc) {
                throw new ActionException(Yii::t('medadmin', 'Прежние версии этого документа не хранятся — открывается текущая из источника.'), 404);
            }
            try {
                [$bytes, $name] = $h->content($doc);

                return [null, $bytes, $name, 'application/pdf'];
            } catch (DocumentException $e) {
                $cloud = DocumentFiles::cloudContent($doc); // источник недоступен — опубликованный есть в облаке
                if ($cloud !== null) {
                    return [null, $cloud, (string) $doc->filename, (string) $doc->mime];
                }
                throw new ActionException($e->getMessage(), 503);
            }
        }
        $path = DocumentFiles::localPath($item, $doc);
        if (is_file($path)) {
            return [$path, null, (string) $item->filename, (string) $item->mime];
        }
        $content = $item === $doc ? DocumentFiles::cloudContent($doc) : null; // локальный оригинал удалён настройкой: берём из хранилища
        if ($content === null) {
            throw new ActionException(Yii::t('medadmin', 'Файл документа не найден на сервере клиники.'), 404);
        }

        return [null, $content, (string) $item->filename, (string) $item->mime];
    }

    /** Прикрепить документ к исследованию из PACS этого пациента (А-16). */
    public static function attach(PatientDocument $doc, string $iuid, int $userId): string
    {
        if ($iuid === '') {
            throw new ActionException(Yii::t('medadmin', 'Выберите исследование.'), 422);
        }
        $patient = Patient::findOne((int) $doc->patient_id) ?? throw new ActionException(Yii::t('medadmin', 'Пациент не найден.'), 404);
        self::assertStudy($patient, $iuid);
        try {
            $new = (new DocumentService())->attach($doc, $iuid, $userId);
        } catch (DocumentException $e) {
            throw new ActionException($e->getMessage(), 422);
        }

        return $new ? Yii::t('medadmin', 'Документ прикреплён к исследованию.') : Yii::t('medadmin', 'Документ уже прикреплён к этому исследованию.');
    }

    /** Открепить от исследования: документ остаётся в списке документов пациента. */
    public static function detach(PatientDocument $doc, string $iuid): string
    {
        return (new DocumentService())->detach($doc, $iuid) ? Yii::t('medadmin', 'Документ откреплён от исследования (из списка документов не удалён).') : Yii::t('medadmin', 'Привязки не было.');
    }

    /** Документ пациента или исключение «не найден» (404): удалённые не считаются. */
    public static function find(int $id, ?int $patientId = null): PatientDocument
    {
        $doc = PatientDocument::findOne($id);
        if ($doc === null || $doc->deleted_at !== null || ($patientId !== null && (int) $doc->patient_id !== $patientId)) {
            throw new ActionException(Yii::t('medadmin', 'Документ не найден.'), 404);
        }

        return $doc;
    }

    /** Исследование должно относиться к ИД этого пациента в PACS: чужой UID прикрепить нельзя. */
    private static function assertStudy(Patient $patient, string $iuid): void
    {
        try {
            StudyDecision::find($patient, $iuid);
        } catch (\yii\web\NotFoundHttpException $e) {
            throw new ActionException($e->getMessage(), 422);
        }
    }

    private static function cloudNote(?PatientDocument $doc): string
    {
        if ($doc === null) {
            return '';
        }
        $doc->refresh();
        if (PortalServer::current() === null) {
            return ' ' . Yii::t('medadmin', '(портал не настроен — пациенту пока не виден)');
        }
        if (!$doc->published) {
            return ' ' . Yii::t('medadmin', 'и скрыт от пациента');
        }

        return ' ' . ($doc->cloudCurrent() ? Yii::t('medadmin', 'и передаётся на портал') : Yii::t('medadmin', '(в облако выгрузить не удалось — нажмите «Опубликовать» позже)'));
    }
}
