<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\patient\PatientListQuery;
use common\components\patient\PatientRecent;
use common\components\patient\PatientSuggest;
use common\models\Patient;
use frontend\modules\api\v1\resources\PatientResource;
use Yii;

/**
 * Пациенты. GET /patients?q=&admin=mine|none|all&adminId=&branch=&deceased=&test=&cabinet=1&page=&per_page= — список с поиском (те же
 * фильтры и тот же запрос PatientListQuery, что в кабинете мед.администратора); GET /patients/{id} — карточка.
 * Объём полей зависит от роли (PatientResource): врач не видит данных кабинета пациента на портале.
 */
class PatientsController extends SecuredController
{
    public function actionIndex()
    {
        $req = Yii::$app->request;
        $admin = (string) $req->get('admin', 'all');
        $filter = [
            'q' => trim((string) $req->get('q', '')),
            'admin' => in_array($admin, ['mine', 'none', 'all'], true) ? $admin : 'all',
            'adminId' => (int) $req->get('adminId'),
            'branch' => (int) $req->get('branch'),
            'deceased' => (int) (bool) $req->get('deceased'),
            'test' => (int) (bool) $req->get('test'),
            'cabinet' => (int) (bool) $req->get('cabinet'),
        ];
        [$page, $per] = $this->paging();
        $query = PatientListQuery::build($filter, (int) Yii::$app->user->id)->orderBy(['id' => SORT_DESC])->with(['cards', 'cabinet']); // сначала новые: по дате добавления карточки
        $total = (int) (clone $query)->count();
        $rows = $query->offset(($page - 1) * $per)->limit($per)->all();

        return $this->ok(PatientResource::listRows($rows), ['page' => $page, 'per_page' => $per, 'total' => $total, 'pages' => (int) ceil($total / $per)]);
    }

    /** GET /patients/filters — значения для фильтров списка: подразделения {id, name} и администраторы (личные учётки мед.администраторов) {id, name}. */
    public function actionFilters()
    {
        $branches = array_map(static fn ($b): array => ['id' => (int) $b->id, 'name' => (string) $b->name], \common\models\Branch::allActive());
        $admins = [];
        foreach (\common\models\MedadminPersonal::adminNames() as $id => $name) {
            $admins[] = ['id' => (int) $id, 'name' => (string) $name];
        }

        return $this->ok(['branches' => $branches, 'admins' => $admins]);
    }

    /** GET /patients/suggest?q=&… — подсказки при вводе в поиск (от 2 знаков, до 8 пациентов, с пометкой, по чему найден); фильтры как у списка. */
    public function actionSuggest()
    {
        $req = Yii::$app->request;
        $admin = (string) $req->get('admin', 'all');
        $r = PatientSuggest::run([
            'q' => trim((string) $req->get('q', '')),
            'admin' => in_array($admin, ['mine', 'none', 'all'], true) ? $admin : 'all',
            'adminId' => (int) $req->get('adminId'),
            'branch' => (int) $req->get('branch'),
            'deceased' => (int) (bool) $req->get('deceased'),
            'test' => (int) (bool) $req->get('test'),
            'cabinet' => (int) (bool) $req->get('cabinet'),
        ], (int) Yii::$app->user->id);
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return $this->ok($r['items'], ['total' => $r['total'], 'q' => $r['q']]);
    }

    /** GET /patients/recent — последние открытые пациенты сотрудника, новые первыми (по умолчанию 5): подсказка в пустом поле поиска. */
    public function actionRecent()
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $limit = max(1, min(PatientRecent::KEEP, (int) Yii::$app->request->get('limit', PatientRecent::SHOW)));

        return $this->ok(PatientRecent::last((int) Yii::$app->user->id, $limit));
    }

    /** POST /patients/{id}/opened — отметить, что сотрудник открыл карточку пациента (экран карточки в СПА зовёт один раз при открытии). */
    public function actionOpened(int $id)
    {
        PatientRecent::touch((int) Yii::$app->user->id, (int) $this->findPatient($id)->id);

        return $this->ok(['opened' => true]);
    }

    public function actionView(int $id)
    {
        return $this->ok(PatientResource::card($this->findPatient($id)));
    }
}
