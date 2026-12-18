<?php

namespace console\controllers;

use Medportal\PortalLink\Sync\PortalClient;
use Medportal\PortalLink\Sync\PortalCommand;
use common\components\sync\PortalPublisher;
use Medportal\PortalLink\Sync\PortalSender;
use common\models\Patient;
use common\models\PatientStudyApproval;
use Medportal\PortalLink\Models\PortalOutbox;
use Medportal\PortalLink\Models\PortalServer;
use common\models\StudyArchive;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Связь с порталом пациента (ТЗ Син-4): проверка, очередь команд, повторная отправка. Подключение — backend → Система → Портал.
 *
 *   php yii portal/ping             # подписанная проверка связи прямо сейчас (очередь не трогает)
 *   php yii portal/status           # настройка и очередь: сколько в очереди, отправлено, отклонено
 *   php yii portal/queue [N]        # последние N команд очереди
 *   php yii portal/flush [--force]  # отправить очередь сейчас (без воркера); --force — не ждать накопившуюся паузу повтора
 *   php yii portal/retry <id|dead>  # вернуть отклонённую команду (или все отклонённые) в очередь
 *   php yii portal/resync [--credentials]  # заново поставить в очередь всё, что клиника считает актуальным: настройки, хранилища, пациентов с кабинетами,
 *                                    исследования, ссылки, документы, видео (после подключения портала или потери данных на нём; spec/AUDIT-FIXES.md, 4.9);
 *                                    --credentials — и вход: временные пароли и ссылки для входа (только после потери БД портала: ссылка закрывает сеансы)
 * Постоянная отправка: systemctl enable --now medportal-worker@portal-sender
 */
class PortalController extends Controller
{
    /** @var bool flush: сбросить паузу повтора у ожидающих команд и отправить сразу */
    public $force = false;
    /** @var bool resync: передать и вход — временные пароли и ссылки для входа (после потери БД портала) */
    public $credentials = false;

    public function options($actionID)
    {
        return array_merge(parent::options($actionID), $actionID === 'flush' ? ['force'] : [], $actionID === 'resync' ? ['credentials'] : []);
    }

    public function actionPing(): int
    {
        $server = PortalServer::first();
        if ($server === null || $server->secret === null || $server->secret === '') {
            $this->stderr("Ошибка: портал не настроен: backend → Система → Портал (адрес, номер ключа, секрет).\n");

            return ExitCode::CONFIG;
        }
        try {
            $json = json_encode(['id' => PortalCommand::newId(), 'type' => PortalCommand::PING, 'payload' => new \stdClass(), 'created_at' => time()], JSON_THROW_ON_ERROR);
            $r = PortalClient::post((string) $server->url, PortalClient::COMMANDS_PATH, (string) $server->key_id, (string) $server->plainSecret(), $json, (int) $server->timeout_sec, (bool) $server->allow_insecure, $server->ca_cert, (bool) $server->verify_host);
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
        if (!$r['ok']) {
            $hint = $r['http'] === 401 ? ' Проверьте номер и секрет ключа и что время на обоих серверах совпадает (допустимо ±5 минут).' : '';
            $this->stderr('Ошибка: ' . $r['error'] . $hint . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }
        $this->stdout("Связь с порталом есть: {$server->url} ответил HTTP {$r['http']}, подпись принята.\n");

        return ExitCode::OK;
    }

    public function actionStatus(): int
    {
        $server = PortalServer::first();
        $this->stdout($server === null ? "Портал не настроен.\n" : sprintf("Портал: %s, ключ %s, %s%s\n", $server->url, $server->key_id, $server->active ? 'включён' : 'ВЫКЛЮЧЕН', $server->allow_insecure ? ', http разрешён (разработка)' : ''));
        foreach ([PortalOutbox::QUEUED, PortalOutbox::SENT, PortalOutbox::DEAD] as $s) {
            $this->stdout(sprintf("  %-12s %d\n", PortalOutbox::statusLabels()[$s], PortalOutbox::find()->where(['status' => $s])->count()));
        }
        $head = PortalOutbox::find()->where(['status' => PortalOutbox::QUEUED])->orderBy('id')->one();
        if ($head !== null && $head->error) {
            $this->stdout("  Очередь стоит на команде #{$head->id} ({$head->type}): {$head->error}\n");
        }

        return ExitCode::OK;
    }

    public function actionQueue(int $limit = 20): int
    {
        foreach (PortalOutbox::find()->orderBy(['id' => SORT_DESC])->limit(max(1, $limit))->all() as $c) {
            $this->stdout(sprintf("#%d %-14s %-10s попыток %d | %s%s\n", $c->id, $c->type, PortalOutbox::statusLabels()[$c->status] ?? $c->status, $c->attempts, $c->entity_key ?? '—', $c->error ? ' | ' . mb_strimwidth($c->error, 0, 120, '…') : ''));
        }

        return ExitCode::OK;
    }

    public function actionFlush(): int
    {
        if ($this->force) {
            PortalOutbox::updateAll(['retry_after' => null], ['status' => PortalOutbox::QUEUED]);
        }
        $r = (new PortalSender())->flush(500);
        $this->stdout(sprintf("Отправлено %d, отклонено порталом %d.%s\n", $r['sent'], $r['dead'], $r['blocked'] ? ' Очередь стоит: ' . $r['blocked'] : ''));

        return $r['blocked'] === null ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    public function actionRetry(string $which): int
    {
        $q = PortalOutbox::find()->where(['status' => PortalOutbox::DEAD]);
        if ($which !== 'dead') {
            $q->andWhere(['id' => (int) $which]);
        }
        $n = 0;
        foreach ($q->all() as $c) {
            $c->status = PortalOutbox::QUEUED;
            $c->attempts = 0;
            $c->retry_after = null;
            $c->error = null;
            $c->save(false);
            $n++;
        }
        $this->stdout("Возвращено в очередь: $n.\n");

        return ExitCode::OK;
    }

    public function actionResync(): int
    {
        if (PortalServer::current() === null) {
            $this->stderr("Ошибка: портал не настроен или выключен.\n");

            return ExitCode::CONFIG;
        }
        // 1. настройки, логотип, хранилища — без них портал не откроет файлы
        $this->stdout('Настройки, логотип, хранилища: ' . PortalPublisher::syncAll() . " команд.\n");
        // 2. пациенты с кабинетом и сами кабинеты (телефон для входа, открыт/закрыт); с --credentials — и вход
        $pt = 0;
        $cred = 0;
        $noPassword = 0;
        foreach (Patient::find()->innerJoinWith('cabinet', false)->orderBy('{{%patient}}.id')->each(200) as $patient) {
            $cab = $patient->cabinet;
            try {
                PortalPublisher::cabinet($patient, $cab);
            } catch (\InvalidArgumentException $e) { // неверные данные одного кабинета (например, телефон) не останавливают остальных
                $this->stderr("Пациент #{$patient->id}: {$e->getMessage()}\n");
                continue;
            }
            $pt++;
            if (!$this->credentials) {
                continue;
            }
            $temp = $cab->tempPassword();
            if ($temp !== null) {
                PortalPublisher::credentials($patient, $cab, \common\components\sync\PortalPassword::hash($temp), true);
                $cred++;
            } elseif ($cab->password_changed_at !== null) {
                $noPassword++; // пароль пациент сменил на портале — клинике он неизвестен
            }
            $key = $cab->linkKey();
            if ($key !== null) {
                PortalPublisher::accessLink($patient, $cab, \Medportal\PortalLink\Sync\AccessKey::hash($key));
                $cred++;
            }
        }
        $this->stdout("В очередь поставлено пациентов с кабинетом: $pt.\n");
        if ($this->credentials) {
            $this->stdout("Вход (временные пароли и ссылки): $cred. Пароль сменён пациентом и клинике неизвестен — выдать новый в карточке: $noPassword.\n");
        }
        $n = 0;
        foreach (PatientStudyApproval::find()->orderBy('id')->each(200) as $ap) {
            $patient = Patient::findOne($ap->patient_id);
            if ($patient === null) {
                continue;
            }
            $study = ['study_iuid' => $ap->study_iuid, 'study_datetime' => $ap->study_datetime, 'mods_in_study' => $ap->modality, 'study_desc' => $ap->description];
            if ($ap->decision !== PatientStudyApproval::APPROVED) {
                \common\components\cabinet\GuestLinks::suspend($patient, (string) $ap->study_iuid);
                $n++;
                continue;
            }
            PortalPublisher::approved($patient, $study);
            \common\components\cabinet\GuestLinks::resend($patient, (string) $ap->study_iuid); // портал мог потерять или закрыть ссылки — выдаём те же снова
            $a = StudyArchive::find()->where(['study_iuid' => $ap->study_iuid, 'patient_id' => $ap->patient_id, 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE])->orderBy(['id' => SORT_DESC])->one();
            if ($a !== null) {
                PortalPublisher::archiveReady($a);
            }
            $n++;
        }
        // документы, видимые пациенту — до видео (видео ссылается на документы) (скрытые портал хранит только как скрытые — после потери БД не нужны)
        $dc = 0;
        if (class_exists(\Medportal\Documents\Publication::class) && Yii::$app->db->getTableSchema('{{%document}}') !== null) {
            foreach (\Medportal\Documents\Models\Document::alive()->andWhere(['visibility' => \Medportal\Documents\Models\Document::VISIBLE])->orderBy('id')->each(200) as $doc) {
                if ($doc->inCloud() && \Medportal\Documents\Publication::send($doc, true)) {
                    $dc++;
                }
            }
        }
        $this->stdout("В очередь поставлено документов: $dc.\n");
        $vd = 0; // видео на портале (опубликованные и скрытые): сведения заново, без уведомлений
        foreach (\common\models\VideoRecord::find()->where(['status' => [\common\models\VideoRecord::PUBLISHED, \common\models\VideoRecord::HIDDEN]])->orderBy('id')->each(200) as $vr) {
            if (PortalPublisher::video($vr)) {
                $vd++;
            }
        }
        $this->stdout("В очередь поставлено видео: $vd.\n");
        $this->stdout("В очередь поставлено исследований: $n. Отправка: php yii portal/flush или воркер portal-sender.\n");

        return ExitCode::OK;
    }
}
