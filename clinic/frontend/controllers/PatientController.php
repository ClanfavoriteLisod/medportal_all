<?php

namespace frontend\controllers;

use common\components\mis\PatientAdmins;
use common\models\Branch;
use common\models\Patient;
use common\models\PatientCabinet;
use common\models\PatientMisCard;
use common\models\User;
use frontend\components\PatientCard;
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
        $labels = PatientCard::labelsOf($pacs);
        $pacs['studies'] = array_values(array_filter($pacs['studies'] ?? [], static fn (array $st): bool => (string) $st['study_iuid'] === $uid));
        if ($pacs['studies'] === []) {
            throw new \yii\web\NotFoundHttpException(Yii::t('medadmin', 'Исследование не найдено.'));
        }
        $docs = PatientCard::documentList($patient);
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->renderPartial('_study', [
            'avail' => PatientCard::availability($pacs, $docs),
            'delivery' => \common\components\pacs\StudyProgress::delivery($pacs['studies'] ?? []),
            'docs' => $docs,
            'events' => \common\models\PatientEvent::forPatient((int) $patient->id),
            'patient' => $patient,
            'st' => $pacs['studies'][0],
            'studyLabels' => $labels,
            'ui' => new \frontend\components\PatientViewHelper($labels),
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
    /** @param array|null $loaded первая порция уже прочитана карточкой (записи по убыванию id, не меньше FEED_PAGE + 1 или все) */
    private function feedPage(Patient $patient, string $feed, int $before, ?array $loaded = null): array
    {
        if ($loaded !== null && $before === 0) {
            $q = null;
        } elseif ($feed === 'events') {
            $q = \common\models\PatientEvent::find()->where(['patient_id' => $patient->id]);
        } else {
            $q = \common\models\PortalActivity::find()->where(['patient_id' => $patient->id])->andWhere(['<>', 'type', 'page.view']);
        }
        if ($q !== null) {
            $q->orderBy(['id' => SORT_DESC])->limit(self::FEED_PAGE + 1);
            if ($before > 0) {
                $q->andWhere(['<', 'id', $before]);
            }
            $rows = $q->all();
        } else {
            $rows = array_slice($loaded, 0, self::FEED_PAGE + 1);
        }
        $more = count($rows) > self::FEED_PAGE;
        $rows = array_slice($rows, 0, self::FEED_PAGE);
        $who = [];
        $labels = [];
        $names = [];
        if ($feed === 'events') {
            $ids = array_values(array_unique(array_filter(array_map(static fn ($e) => $e->user_id, $rows))));
            foreach ($ids === [] ? [] : \common\models\User::find()->with('profile')->where(['id' => $ids])->all() as $u) {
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

        // вкладки карточки — блоки модулей; данные каждый блок берёт из PatientCard по первому обращению
        return $this->render('view', ['card' => new PatientCard($patient, fn (Patient $p, string $feed, int $before, ?array $loaded = null): array => $this->feedPage($p, $feed, $before, $loaded))]);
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




    /** @return array<int,string> id => имя: мед.администраторы (кому можно передать пациента) */
    /** Личные мед.администраторы (общие учётки группы в список не попадают — см. MedadminPersonal). */
    private function medadminUsers(): array
    {
        return \common\models\MedadminPersonal::adminNames();
    }

    /**
     * Живые обновления карточки: POST /patient/live-ticket (темы в теле) → JSON {ticket, path, expires_in}.
     * Не /live/ticket: всё под /live/ Apache отдаёт хабу живых обновлений (docs/LIVE.md), до приложения запрос не дошёл бы.
     */
    public function actionLiveTicket()
    {
        $response = Yii::$app->response;
        $response->format = \yii\web\Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $topics = Yii::$app->request->post('topics');
        if (!is_array($topics)) {
            $response->statusCode = 422;

            return ['enabled' => true, 'error' => Yii::t('medadmin', 'Нужен список topics.')];
        }
        try {
            $ticket = \common\components\live\LiveTickets::issue(Yii::$app->user->identity, $topics, null);
        } catch (\InvalidArgumentException $e) {
            $response->statusCode = 422;

            return ['enabled' => true, 'error' => $e->getMessage()];
        }

        return ['enabled' => true, 'ticket' => $ticket, 'path' => \common\components\live\LiveTickets::STREAM_PATH, 'expires_in' => \common\components\live\LiveTickets::TTL];
    }
}
