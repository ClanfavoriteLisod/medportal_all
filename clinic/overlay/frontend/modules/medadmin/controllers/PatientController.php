<?php

namespace frontend\modules\medadmin\controllers;

use common\components\mis\PatientAdmins;
use common\models\Branch;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientMisCard;
use common\models\User;
use Yii;
use yii\data\ActiveDataProvider;

/**
 * Пациенты в кабинете мед.администратора: список с поиском и фильтрами, подсказки поиска, журнал активности на портале
 * и карточка пациента (`view` собирает данные для `views/patient/view.php` и его частей `_*.php`).
 *
 * Изменяющие действия карточки вынесены: кабинет и вход на портал — `CabinetController`, исследования и архивы — `StudyController`.
 * Записи приходят из МИС воркерами импорта (docs/MIS-IMPORT.md). Права и verbs — в SecuredController модуля.
 */
class PatientController extends PatientBaseController
{
    /**
     * Параметры (GET): q — поиск; admin — mine | none | all (чьи пациенты; по умолчанию мои, none — «Без администратора»);
     * adminId — конкретный администратор (перекрывает admin); branch — подразделение; deceased, test — показать только умерших / только тестовых (обе — тех и других; без них те и другие скрыты).
     * Читаются вручную: форма присылает пустые значения («adminId=&branch=»), а типизированные параметры действия на них падают с 400.
     */
    public function actionIndex()
    {
        $f = $this->filterFromRequest();
        $query = $this->searchQuery($f)->orderBy(['id' => SORT_DESC])->with(['cards', 'cabinet']); // сначала новые: по дате добавления карточки (идентификатор растёт вместе с датой)

        $provider = new ActiveDataProvider(['query' => $query, 'pagination' => ['pageSize' => 50]]);
        $allCards = [];
        foreach ($provider->getModels() as $p) {
            foreach ($p->cards as $c) {
                $allCards[] = $c;
            }
        }

        return $this->render('index', [
            'provider' => $provider,
            'cardAdmins' => PatientAdmins::forCards($allCards),
            'viewerBranches' => PatientAdmins::branchesOf((int) Yii::$app->user->id),
            'filter' => $f,
            'branches' => Branch::allActive(),
            'branchNames' => Branch::find()->select('name')->indexBy('id')->column(),
            'admins' => $this->medadminUsers(),
        ]);
    }

    /**
     * Журнал активности пациентов на портале: входы, неудачи и блокировки, скачивания и открытия, отправки, смена пароля и ссылки, просмотры разделов
     * (последние 300; по одному пациенту — ?patient=id). Фильтр по группе событий.
     */
    public function actionActivity(string $group = '', int $patient = 0)
    {
        $q = \common\models\PortalActivity::find()->orderBy(['id' => SORT_DESC])->limit(300);
        if (isset(\common\models\PortalActivity::GROUPS[$group])) {
            $q->andWhere(['type' => \common\models\PortalActivity::GROUPS[$group]]);
        } else {
            $group = '';
            $q->andWhere(['<>', 'type', 'page.view']); // просмотры разделов — отдельной группой: иначе забивают журнал
        }
        $one = $patient > 0 ? $this->findPatient($patient) : null;
        if ($one !== null) {
            $q->andWhere(['patient_id' => $one->id]);
        }
        $rows = $q->all();
        $ids = array_filter(array_unique(array_map(static fn ($r) => (int) $r->patient_id, $rows)));
        $patients = $ids === [] ? [] : Patient::find()->where(['id' => $ids])->indexBy('id')->all();

        return $this->render('activity', ['rows' => $rows, 'patients' => $patients, 'names' => \common\models\PortalActivity::names($rows), 'group' => $group, 'one' => $one]);
    }

    /**
     * Подсказки при вводе в поиск: до 8 пациентов по тем же фильтрам, что и список, и пометка, ПО ЧЕМУ найден каждый (ФИО, ИД карточки, ИД, телефон).
     * GET q (от 2 знаков) и фильтры формы; ответ JSON {items:[{id,name,dob,why,text,branches,url}], total}.
     */
    public function actionSuggest()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        $r = \common\components\patient\PatientSuggest::run($this->filterFromRequest(), (int) Yii::$app->user->id);
        foreach ($r['items'] as &$item) {
            $item['url'] = \yii\helpers\Url::to(['view', 'id' => $item['id']]);
        }
        unset($item);

        return $r;
    }

    /**
     * Один блок исследования (HTML карточки `_study`) для живого обновления: страница заменяет только его, когда подготовка закончилась или сменила состояние.
     * Данные те же, что у карточки пациента, но считаются только для одного исследования. GET id, uid.
     */
    public function actionStudyBlock(int $id, string $uid)
    {
        $patient = $this->findPatient($id);
        \common\components\cabinet\GuestLinks::ensureAll($patient); // у подтверждённых исследований с готовым архивом есть ссылка
        $cards = PatientMisCard::find()->where(['patient_id' => $patient->id])->orderBy(['branch_id' => SORT_ASC])->all();
        $pacs = \common\components\pacs\PacsStudyFinder::forPatient($patient, $cards, Branch::find()->indexBy('id')->all());
        $labels = [];
        foreach ($pacs['studies'] ?? [] as $st0) {
            $labels[(string) $st0['study_iuid']] = trim(trim((string) ($st0['mods_in_study'] ?? '') . ' ' . (string) ($st0['study_desc'] ?? '')) . ' · ' . substr((string) ($st0['study_datetime'] ?? ''), 0, 16), ' ·');
        }
        $pacs['studies'] = array_values(array_filter($pacs['studies'] ?? [], static fn (array $st): bool => (string) $st['study_iuid'] === $uid));
        if ($pacs['studies'] === []) {
            throw new \yii\web\NotFoundHttpException(Yii::t('medadmin', 'Исследование не найдено.'));
        }
        $docs = $this->documentList($patient);
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->renderPartial('_study', [
            'avail' => $this->availability($pacs, $docs),
            'delivery' => $this->delivery($pacs),
            'docs' => $docs,
            'events' => \common\models\PatientEvent::forPatient((int) $patient->id),
            'patient' => $patient,
            'st' => $pacs['studies'][0],
            'studyLabels' => $labels,
            'ui' => new \frontend\modules\medadmin\components\PatientViewHelper($labels),
        ]);
    }

    /** Размер порции журналов на вкладке «Активність». */
    private const FEED_PAGE = 30;

    /**
     * Порция журнала для вкладки «Активність» (JSON {html, more, next}): `feed=events` — действия сотрудников, `feed=activity` — действия пациента на портале;
     * `before` — id последней уже показанной записи (новые первыми). Страница дозапрашивает порции, когда прокрутка блока доходит до конца.
     */
    public function actionFeed(int $id, string $feed = 'activity', int $before = 0)
    {
        $patient = $this->findPatient($id);
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->feedPage($patient, $feed === 'events' ? 'events' : 'activity', max(0, $before));
    }

    /** Одна порция журнала: готовые строки таблицы, есть ли ещё и курсор следующей порции. */
    private function feedPage(Patient $patient, string $feed, int $before): array
    {
        if ($feed === 'events') {
            $q = \common\models\PatientEvent::find()->where(['patient_id' => $patient->id]);
        } else {
            $q = \common\models\PortalActivity::find()->where(['patient_id' => $patient->id])->andWhere(['<>', 'type', 'page.view']);
        }
        $q->orderBy(['id' => SORT_DESC])->limit(self::FEED_PAGE + 1);
        if ($before > 0) {
            $q->andWhere(['<', 'id', $before]);
        }
        $rows = $q->all();
        $more = count($rows) > self::FEED_PAGE;
        $rows = array_slice($rows, 0, self::FEED_PAGE);
        $who = [];
        $labels = [];
        $names = [];
        if ($feed === 'events') {
            $ids = array_values(array_unique(array_filter(array_map(static fn ($e) => $e->user_id, $rows))));
            foreach ($ids === [] ? [] : \common\models\User::find()->where(['id' => $ids])->all() as $u) {
                $who[(int) $u->id] = (string) $u->displayName;
            }
            $labels = \common\components\patient\EventText::labels((int) $patient->id, array_map(static fn ($e) => (string) $e->detail, $rows));
        } else {
            $names = \common\models\PortalActivity::names($rows);
        }

        return [
            'html' => $this->renderPartial('_feed-rows', ['feed' => $feed, 'rows' => $rows, 'names' => $names, 'labels' => $labels, 'who' => $who]),
            'more' => $more,
            'next' => $more && $rows !== [] ? (int) end($rows)->id : 0,
        ];
    }

    /** GET: последние открытые пациенты сотрудника (подсказка в пустом поле поиска): JSON {items:[{id,name,dob,branches,flags,opened_at,url}]}. */
    public function actionRecent()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $items = \common\components\patient\PatientRecent::last((int) Yii::$app->user->id);
        foreach ($items as &$item) {
            $item['url'] = \yii\helpers\Url::to(['view', 'id' => $item['id']]);
        }
        unset($item);

        return ['items' => $items];
    }

    public function actionView(int $id)
    {
        $patient = $this->findPatient($id);
        if (!Yii::$app->request->isAjax) { // фоновое обновление карточки — не «открытие»
            \common\components\patient\PatientRecent::touch((int) Yii::$app->user->id, (int) $patient->id);
        }
        $cards = PatientMisCard::find()->where(['patient_id' => $patient->id])->orderBy(['branch_id' => SORT_ASC])->all();
        $pacs = \common\components\pacs\PacsStudyFinder::forPatient($patient, $cards, Branch::find()->indexBy('id')->all());
        $docs = $this->documentList($patient);
        $jobs = \common\models\PacsDownloadJob::find()->where(['patient_id' => $patient->id])->orderBy(['id' => SORT_DESC])->limit(100)->all();
        $activity = \common\models\PortalActivity::find()->where(['patient_id' => $patient->id])->andWhere(['<>', 'type', 'page.view'])->orderBy(['id' => SORT_DESC])->limit(50)->all();

        return $this->render('view', [
            'events' => \common\models\PatientEvent::forPatient((int) $patient->id),
            'shares' => \common\models\PortalShare::sharedByPatient((int) $patient->id),
            'jobs' => $jobs,
            'notifications' => \common\components\notify\NotificationHistory::forPatient((int) $patient->id),
            'jobArchives' => \common\models\StudyArchive::forJobs(array_map(static fn ($j) => (int) $j->id, $jobs)),
            'uploads' => \common\models\PatientUpload::find()->where(['patient_id' => $patient->id])->orderBy(['id' => SORT_DESC])->limit(100)->all(),
            'patient' => $patient,
            'cards' => $cards,
            'branches' => Branch::find()->indexBy('id')->all(),
            'cardAdmins' => PatientAdmins::forCards($cards),
            'viewerBranches' => PatientAdmins::branchesOf((int) Yii::$app->user->id),
            'pacs' => $pacs,
            'docs' => $docs,
            'avail' => $this->availability($pacs, $docs),
            'delivery' => $this->delivery($pacs),
            'portalContact' => PatientAdmins::contact($patient),
            'activity' => $activity,
            'feeds' => ['events' => $this->feedPage($patient, 'events', 0), 'activity' => $this->feedPage($patient, 'activity', 0)],
            'lockedUntil' => \common\models\PortalActivity::lockedUntil((int) $patient->id),
            'activityNames' => \common\models\PortalActivity::names($activity),
            'loginFailed24' => (int) \common\models\PortalActivity::find()->where(['patient_id' => $patient->id, 'type' => 'login.failed'])->andWhere(['>=', 'created_at', time() - 86400])->count(),
        ]);
    }

    /** Фильтры списка из строки запроса (общие для списка и подсказок). */
    private function filterFromRequest(): array
    {
        $request = Yii::$app->request;
        $admin = (string) $request->get('admin', 'all'); // по умолчанию — все пациенты
        if (!in_array($admin, ['mine', 'none', 'all'], true)) {
            $admin = 'mine';
        }

        return [
            'q' => trim((string) $request->get('q', '')),
            'admin' => $admin,
            'adminId' => (int) $request->get('adminId'),
            'branch' => (int) $request->get('branch'),
            'deceased' => (int) (bool) $request->get('deceased'),
            'test' => (int) (bool) $request->get('test'),
            'cabinet' => (int) (bool) $request->get('cabinet'),
        ];
    }

    /** Запрос пациентов по фильтрам формы (без сортировки и подгрузки связей); сам запрос — в PatientListQuery. */
    private function searchQuery(array $f): \yii\db\ActiveQuery
    {
        return \common\components\patient\PatientListQuery::build($f, (int) Yii::$app->user->id);
    }

    /**
     * Документы пациента для карточки (А-7): список с фильтром по типу, дате (GET dfrom, dto) и статусу (GET dstatus), состояние публикации,
     * привязки к исследованиям. Фильтр читается вручную (форма присылает пустые значения).
     *
     * @return array{all:\common\models\PatientDocument[],items:\common\models\PatientDocument[],status:array<string,array{0:string,1:string}>,links:array<int,string[]>,byStudy:array<string,\common\models\PatientDocument[]>,filter:array<string,string>,total:int}
     */
    private function documentList(Patient $patient): array
    {
        $r = Yii::$app->request;
        $filter = ['dtype' => (string) $r->get('dtype', ''), 'dstatus' => (string) $r->get('dstatus', ''), 'dfrom' => (string) $r->get('dfrom', ''), 'dto' => (string) $r->get('dto', '')];
        return \common\components\document\DocumentList::forPatient($patient, $filter);
    }

    /**
     * Есть ли файлы в текущем хранилище: для готовых архивов исследований и облачных копий документов (по одному запросу exists на объект). Показывается в карточке,
     * чтобы после смены хранилища или потери объекта было видно, что скачать нельзя.
     *
     * @return array{archive:array<int,array{0:string,1:?string}>,doc:array<int,array{0:string,1:?string}>}
     */
    private function availability(array $pacs, array $docs): array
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

    /**
     * Состояние передачи исследования на портал: study_iuid => queued | sent | dead. «Передано» засчитывается только если последняя команда несла статус «ready»
     * (иначе это старое «готовится», а команда с архивом ещё впереди).
     *
     * @return array<string,string>
     */
    private function delivery(array $pacs): array
    {
        return \common\components\pacs\StudyProgress::delivery($pacs['studies'] ?? []);
    }

    /** @return array<int,string> id => имя: пользователи с ролью medadmin (кому можно передать пациента) */
    /** Личные мед.администраторы (общие учётки группы в список не попадают — см. MedadminPersonal). */
    private function medadminUsers(): array
    {
        return \common\models\MedadminPersonal::adminNames();
    }
}
