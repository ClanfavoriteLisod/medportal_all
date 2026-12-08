<?php
// namespace frontend\modules\medadmin\components

declare(strict_types=1);

namespace frontend\modules\medadmin\components;

use common\components\mis\PatientAdmins;
use common\models\Branch;
use common\models\Patient;
use common\models\PatientMisCard;
use Yii;

/**
 * Данные карточки пациента для блоков (вкладок) модулей: всё загружается по первому обращению и запоминается,
 * поэтому блок, которого нет (модуль выключен, нет права), свои запросы не делает, а общие данные (PACS, документы)
 * читаются один раз на всю карточку. Блоки — классы CardBlock модулей (AppModule::blocks(), интерфейс `medadmin.patient`).
 */
final class PatientCard
{
    public Patient $patient;

    /** @var callable(Patient,string,int):array порция журнала вкладки «Журнал» (PatientController::feedPage) */
    private $feedPage;

    /** @var array<string,mixed> */
    private array $memo = [];

    public function __construct(Patient $patient, callable $feedPage)
    {
        $this->patient = $patient;
        $this->feedPage = $feedPage;
    }

    private function once(string $key, callable $load)
    {
        if (!array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $load();
        }

        return $this->memo[$key];
    }

    private function pid(): int
    {
        return (int) $this->patient->id;
    }

    /** @return PatientMisCard[] */
    public function cards(): array
    {
        return $this->once('cards', fn () => PatientMisCard::find()->where(['patient_id' => $this->patient->id])->orderBy(['branch_id' => SORT_ASC])->all());
    }

    /** @return array<int,Branch> */
    public function branches(): array
    {
        return $this->once('branches', static fn () => Branch::find()->indexBy('id')->all());
    }

    /** Первичная карточка: её ИД совпадает с ИД персоны (адрес и e-mail — оттуда). */
    public function primaryCard(): ?PatientMisCard
    {
        return $this->once('primaryCard', function () {
            foreach ($this->cards() as $c) {
                if ((string) $c->mis_moid === (string) $this->patient->moid) {
                    return $c;
                }
            }

            return null;
        });
    }

    /** @return array{configured:bool,ids:string[],studies:array,error:?string} */
    public function pacs(): array
    {
        return $this->once('pacs', fn () => \common\components\pacs\PacsStudyFinder::forPatient($this->patient, $this->cards(), $this->branches()));
    }

    /** @return array<string,string> study_iuid => «тип · дата» (подписи для ссылок «прикреплено к исследованию») */
    public function studyLabels(): array
    {
        return $this->once('studyLabels', fn () => self::labelsOf($this->pacs()));
    }

    /** @return array<string,string> */
    public static function labelsOf(array $pacs): array
    {
        $labels = [];
        foreach ($pacs['studies'] ?? [] as $st) {
            $labels[(string) $st['study_iuid']] = trim(trim((string) ($st['mods_in_study'] ?? '') . ' ' . (string) ($st['study_desc'] ?? '')) . ' · ' . substr((string) ($st['study_datetime'] ?? ''), 0, 16), ' ·');
        }

        return $labels;
    }

    public function ui(): PatientViewHelper
    {
        return $this->once('ui', fn () => new PatientViewHelper($this->studyLabels()));
    }

    /**
     * Документы пациента: список с фильтром по типу, дате (GET dfrom, dto) и статусу (GET dstatus), состояние публикации, привязки к исследованиям.
     * Фильтр читается вручную (форма присылает пустые значения).
     */
    public function docs(): array
    {
        return $this->once('docs', fn () => self::documentList($this->patient));
    }

    public static function documentList(Patient $patient): array
    {
        $r = Yii::$app->request;
        $filter = ['dtype' => (string) $r->get('dtype', ''), 'dstatus' => (string) $r->get('dstatus', ''), 'dfrom' => (string) $r->get('dfrom', ''), 'dto' => (string) $r->get('dto', '')];

        return \common\components\document\DocumentList::forPatient($patient, $filter);
    }

    /**
     * Есть ли файлы в текущем хранилище: для готовых архивов исследований и облачных копий документов (по одному запросу exists на объект).
     *
     * @return array{archive:array<int,array{0:string,1:?string}>,doc:array<int,array{0:string,1:?string}>}
     */
    public function avail(): array
    {
        return $this->once('avail', fn () => self::availability($this->pacs(), $this->docs()));
    }

    public static function availability(array $pacs, array $docs): array
    {
        $out = ['archive' => [], 'doc' => []];
        foreach ($pacs['studies'] ?? [] as $st) {
            $ar = $st['archive'] ?? null;
            if ($ar !== null && $ar->status === \common\models\StudyArchive::READY && $ar->upload_status === \common\models\StudyArchive::UP_DONE && $ar->storage_key !== null) {
                $out['archive'][(int) $ar->id] = \common\components\storage\StorageCheck::check((string) $ar->storage_key, $ar->storage_code);
            }
        }
        foreach ($docs['all'] as $d) {
            if ($d->cloudCurrent()) {
                $out['doc'][(int) $d->id] = \common\components\storage\StorageCheck::check((string) $d->storage_key, $d->storage_code);
            }
        }

        return $out;
    }

    /** @return array<string,string> study_iuid => queued | sent | dead (последняя команда исследования порталу) */
    public function delivery(): array
    {
        return $this->once('delivery', fn () => \common\components\pacs\StudyProgress::delivery($this->pacs()['studies'] ?? []));
    }

    public function events(): array
    {
        return $this->once('events', fn () => \common\models\PatientEvent::forPatient($this->pid()));
    }

    public function shares(): array
    {
        return $this->once('shares', fn () => \common\models\PortalShare::sharedByPatient($this->pid()));
    }

    /** @return \common\models\PacsDownloadJob[] */
    public function jobs(): array
    {
        return $this->once('jobs', fn () => \common\models\PacsDownloadJob::find()->where(['patient_id' => $this->patient->id])->orderBy(['id' => SORT_DESC])->limit(100)->all());
    }

    public function jobArchives(): array
    {
        return $this->once('jobArchives', fn () => \common\models\StudyArchive::forJobs(array_map(static fn ($j) => (int) $j->id, $this->jobs())));
    }

    /** @return \common\models\PatientUpload[] */
    public function uploads(): array
    {
        return $this->once('uploads', fn () => \common\models\PatientUpload::find()->where(['patient_id' => $this->patient->id])->orderBy(['id' => SORT_DESC])->limit(100)->all());
    }

    /** Нерассмотренные отправки пациента. */
    public function openUploads(): int
    {
        return count(array_filter($this->uploads(), static fn ($u) => in_array($u->status, ['uploaded', 'checking', 'review', 'accepted'], true)));
    }

    public function notifications(): array
    {
        return $this->once('notifications', fn () => \common\components\notify\NotificationHistory::forPatient($this->pid()));
    }

    /** @return \common\models\PortalActivity[] последние действия пациента на портале */
    public function activity(): array
    {
        return $this->once('activity', fn () => \common\models\PortalActivity::find()->where(['patient_id' => $this->patient->id])->andWhere(['<>', 'type', 'page.view'])->orderBy(['id' => SORT_DESC])->limit(50)->all());
    }

    public function activityNames(): array
    {
        return $this->once('activityNames', fn () => \common\models\PortalActivity::names($this->activity()));
    }

    /** @return array<string,array{html:string,more:bool,next:int}> первые порции журналов */
    public function feeds(): array
    {
        return $this->once('feeds', function (): array {
            // первая порция журналов — из уже прочитанного карточкой (история событий и действия на портале), без повторных запросов
            $events = [];
            foreach ($this->events() as $byKey) {
                foreach ($byKey as $list) {
                    array_push($events, ...$list);
                }
            }
            usort($events, static fn ($a, $b) => (int) $b->id <=> (int) $a->id);

            return ['events' => ($this->feedPage)($this->patient, 'events', 0, $events), 'activity' => ($this->feedPage)($this->patient, 'activity', 0, $this->activity())];
        });
    }

    public function lockedUntil(): ?int
    {
        return $this->once('lockedUntil', fn () => \common\models\PortalActivity::lockedUntil($this->pid()));
    }

    public function loginFailed24(): int
    {
        return $this->once('loginFailed24', fn () => (int) \common\models\PortalActivity::find()->where(['patient_id' => $this->patient->id, 'type' => 'login.failed'])->andWhere(['>=', 'created_at', time() - 86400])->count());
    }

    public function cardAdmins(): array
    {
        return $this->once('cardAdmins', fn () => PatientAdmins::forCards($this->cards()));
    }

    public function portalContact(): ?array
    {
        return $this->once('portalContact', fn () => PatientAdmins::contact($this->patient));
    }
}
