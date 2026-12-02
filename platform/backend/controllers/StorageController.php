<?php

namespace backend\controllers;

use common\components\storage\StorageAssignments;
use common\components\storage\StorageHooks;
use common\components\storage\StorageProfileConfig;
use common\components\storage\StoragePurposes;
use common\components\storage\StorageRegistry;
use common\components\storage\StorageTester;
use common\components\storage\StorageUsage;
use common\models\AuditLog;
use common\models\StorageAccess;
use common\models\StorageAssignment;
use common\models\StorageProfile;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Backend → «Хранилища»: хранилища (где лежат файлы), их доступы (ключи) и назначения (для чего какое хранилище; список — StoragePurposes).
 * Записи помнят код хранилища, в которое выгружены, поэтому после смены назначения старые записи продолжают работать. Секреты хранятся зашифрованными.
 * Доступ — право manageSystem (общие правила в SecuredController); изменяющие действия — только POST (проверка в действии).
 */
class StorageController extends SecuredController
{
    /** Хранилища: где, основной доступ, записи, в каких назначениях. */
    public function actionIndex()
    {
        $profiles = StorageProfile::find()->with(['access', 'accesses'])->orderBy(['id' => SORT_ASC])->all();
        $used = [];
        foreach (StorageAssignment::find()->all() as $a) {
            $used[(int) $a->profile_id][] = StoragePurposes::get($a->purpose)['label'] ?? $a->purpose;
        }

        return $this->render('index', [
            'profiles' => $profiles,
            'usage' => StorageUsage::counts(),
            'used' => $used,
            'legacy' => Yii::$app->has('storage'),
            'legacyAdoptable' => StorageUsage::legacyAdoptable(),
        ]);
    }

    /** Новое хранилище (по умолчанию S3, шифрование AES256) и, по желанию, его основной доступ. */
    public function actionCreate()
    {
        return $this->form(new StorageProfile(['driver' => 's3', 'encryption' => 'AES256', 'region' => 'eu-central-1', 'path_style' => 0]));
    }

    /** Правка хранилища (ключи — на странице «Доступы»). */
    public function actionUpdate(int $id)
    {
        return $this->form($this->find($id));
    }

    private function form(StorageProfile $model)
    {
        $access = new StorageAccess(['name' => 'Основной', 'mode' => StorageAccess::WRITE]);
        if (Yii::$app->request->isPost && $model->load(Yii::$app->request->post())) {
            $isNew = $model->isNewRecord;
            $access->load(Yii::$app->request->post());
            $old = $isNew ? null : (string) $model->getOldAttribute('code');
            $errors = $model->validateForm();
            if (!$isNew && $old !== $model->code && StorageUsage::total($old) > 0) {
                $errors[] = 'Код нельзя менять: в хранилище есть записи.';
            }
            $q = StorageProfile::find()->where(['code' => $model->code]);
            if (!$isNew) {
                $q->andWhere(['<>', 'id', $model->id]);
            }
            if ($q->exists()) {
                $errors[] = 'Хранилище с таким кодом уже есть.';
            }
            $withAccess = $isNew && (trim((string) $access->access_key) !== '' || trim((string) $access->newSecret) !== '');
            if ($isNew && $model->driver !== 'local') {
                $errors = array_merge($errors, StorageProfileConfig::validateAccess((string) $model->driver, $access->access_key, $access->hasSecret()));
            }
            foreach ($errors as $e) {
                $model->addError('code', $e);
            }
            if (!$model->hasErrors() && $model->save(false)) {
                if ($withAccess && $model->driver !== 'local') {
                    $access->profile_id = (int) $model->id;
                    $access->save(false);
                    $model->updateAttributes(['access_id' => $access->id]);
                }
                $model->ensureSignAccess();
                StorageRegistry::reset();
                StorageHooks::current()->changed($old !== null && $old !== $model->code ? $old : null);
                Yii::$app->session->setFlash('success', $isNew ? 'Хранилище создано. Выберите его в «Назначениях», чтобы туда пошли новые файлы.' : 'Изменения сохранены.');

                return $this->redirect(['index']);
            }
        }

        return $this->render('form', ['model' => $model, 'access' => $access, 'drivers' => StorageProfileConfig::DRIVERS, 'encryptions' => StorageProfileConfig::ENCRYPTION]);
    }

    /** Проверка хранилища основным доступом (запись, чтение, ссылка, удаление тестового объекта). */
    public function actionTest(int $id)
    {
        $this->requirePost();
        $p = $this->find($id);
        $r = $this->probe($p, null, StorageAccess::WRITE);
        Yii::$app->session->setFlash($r['ok'] ? 'success' : 'danger', 'Проверка «' . $p->name . '»: ' . implode('; ', $r['lines']));

        return $this->redirect(['index']);
    }

    /** Привязать записи без хранилища (созданные до хранилищ в backend, лежат в хранилище из файла настроек) — когда хранилище описывает то же место. */
    public function actionAdopt(int $id)
    {
        $this->requirePost();
        $p = $this->find($id);
        $n = StorageUsage::adopt((string) $p->code);
        AuditLog::log('storage_profile', $p->id, AuditLog::ACTION_RUN, ['adopt' => [null, "привязано записей без хранилища: $n"]]);
        Yii::$app->session->setFlash('success', "К хранилищу «{$p->name}» привязано записей: $n.");

        return $this->redirect(['index']);
    }

    /** Удаление хранилища: нельзя, пока в нём есть записи или оно выбрано в назначениях. */
    public function actionDelete(int $id)
    {
        $this->requirePost();
        $p = $this->find($id);
        $why = StorageAssignments::profileBlockers($p);
        if ($why !== []) {
            Yii::$app->session->setFlash('danger', 'Хранилище «' . $p->name . '» удалить нельзя: ' . implode(' ', $why));
        } else {
            $p->delete();
            StorageRegistry::reset();
            StorageHooks::current()->changed((string) $p->code);
            Yii::$app->session->setFlash('success', 'Хранилище удалено.');
        }

        return $this->redirect(['index']);
    }

    /** Доступы хранилища: список, добавление, правка (?edit=id). */
    public function actionAccess(int $id, ?int $edit = null)
    {
        $p = $this->find($id);
        $model = $edit !== null ? (StorageAccess::findOne(['id' => $edit, 'profile_id' => $p->id]) ?? throw new NotFoundHttpException('Доступ не найден.'))
            : new StorageAccess(['profile_id' => $p->id, 'mode' => StorageAccess::READ]);
        if (Yii::$app->request->isPost && $model->load(Yii::$app->request->post())) {
            if ($model->validate()) {
                $errors = StorageProfileConfig::driver((string) $p->driver) === 'local'
                    ? (!$model->hasSecret() ? ['Нужен ключ подписи ссылок.'] : [])
                    : StorageProfileConfig::validateAccess((string) $p->driver, $model->access_key, $model->hasSecret());
                foreach ($errors as $e) {
                    $model->addError('access_key', $e);
                }
            }
            if (!$model->hasErrors() && $model->save(false)) {
                if ($p->access_id === null && StorageAccess::find()->where(['profile_id' => $p->id])->count() == 1 && $model->mode === StorageAccess::WRITE) {
                    $p->updateAttributes(['access_id' => $model->id]); // первый доступ с записью — основной
                }
                StorageRegistry::reset();
                StorageHooks::current()->changed();
                Yii::$app->session->setFlash('success', 'Доступ сохранён.');

                return $this->redirect(['access', 'id' => $p->id]);
            }
        }

        return $this->render('access', ['profile' => $p, 'model' => $model, 'accesses' => $p->accesses]);
    }

    /** Сделать доступ основным: им работает само приложение. Проверяется перед сменой. */
    public function actionAccessMain(int $id)
    {
        $this->requirePost();
        $a = $this->findAccess($id);
        $p = $a->profile;
        $r = $this->probe($p, $a, $a->mode);
        if (!$r['ok']) {
            Yii::$app->session->setFlash('danger', 'Доступ не сделан основным: проверка не пройдена (' . implode('; ', $r['lines']) . ').');

            return $this->redirect(['access', 'id' => $p->id]);
        }
        foreach (StoragePurposes::own() as $purpose) {
            if (StorageRegistry::codeFor($purpose) === $p->code && !$a->allows(StoragePurposes::get($purpose)['mode']) && StorageProfileConfig::driver((string) $p->driver) !== 'local') {
                Yii::$app->session->setFlash('danger', 'Хранилище выбрано в назначении «' . StoragePurposes::get($purpose)['label'] . '», ему нужна запись, а доступ — только чтение.');

                return $this->redirect(['access', 'id' => $p->id]);
            }
        }
        $old = $p->access_id;
        $p->updateAttributes(['access_id' => $a->id]);
        AuditLog::log('storage_profile', $p->id, AuditLog::ACTION_UPDATE, ['access_id' => [$old, $a->id]]);
        StorageRegistry::reset();
        StorageHooks::current()->changed();
        Yii::$app->session->setFlash('success', 'Основной доступ хранилища «' . $p->name . '»: «' . $a->name . '».');

        return $this->redirect(['access', 'id' => $p->id]);
    }

    /** Проверка доступа: «запись» — полный тест, «чтение» — наличие и ссылка без записи. */
    public function actionAccessTest(int $id)
    {
        $this->requirePost();
        $a = $this->findAccess($id);
        $r = $this->probe($a->profile, $a, $a->mode);
        Yii::$app->session->setFlash($r['ok'] ? 'success' : 'danger', 'Проверка доступа «' . $a->name . '»: ' . implode('; ', $r['lines']));

        return $this->redirect(['access', 'id' => $a->profile_id]);
    }

    /** Удаление доступа: нельзя основной и выбранный в назначениях. */
    public function actionAccessDelete(int $id)
    {
        $this->requirePost();
        $a = $this->findAccess($id);
        $why = StorageAssignments::accessBlockers($a);
        if ($why !== []) {
            Yii::$app->session->setFlash('danger', 'Доступ «' . $a->name . '» удалить нельзя: ' . implode(' ', $why));
        } else {
            $a->delete();
            StorageRegistry::reset();
            StorageHooks::current()->changed();
            Yii::$app->session->setFlash('success', 'Доступ удалён.');
        }

        return $this->redirect(['access', 'id' => $a->profile_id]);
    }

    /** Назначения: для чего какое хранилище (и доступ — для другой стороны). */
    public function actionAssignments()
    {
        $profiles = StorageProfile::find()->with('accesses')->where(['<>', 'driver', StorageProfileConfig::REMOTE_DRIVER])->andWhere(['<>', 'driver', StorageProfileConfig::REMOTE_DRIVER_OLD])->orderBy(['name' => SORT_ASC])->all();
        $rows = [];
        foreach (StoragePurposes::all() as $code => $def) {
            $rows[$code] = StorageAssignments::rows($code);
        }

        return $this->render('assignments', ['purposes' => StoragePurposes::all(), 'rows' => $rows, 'profiles' => $profiles, 'warnings' => StorageAssignments::warnings()]);
    }

    /** Сохранить обычное назначение: хранилище (пусто — выключить) и доступ. Хранилище для своих файлов проверяется перед сменой. */
    public function actionAssign(string $purpose)
    {
        $this->requirePost();
        $req = Yii::$app->request;
        $profileId = (int) $req->post('profile_id') ?: null;
        $accessId = (int) $req->post('access_id') ?: null;
        $errors = StorageAssignments::set($purpose, $profileId, $accessId);
        $label = StoragePurposes::get($purpose)['label'] ?? $purpose;
        Yii::$app->session->setFlash($errors === [] ? 'success' : 'danger', $errors === [] ? "«{$label}»: сохранено. Новые файлы идут в выбранное хранилище; прежние остаются в своих." : "«{$label}»: " . implode(' ', $errors));

        return $this->redirect(['assignments']);
    }

    /** Добавить хранилище в назначение-список или сменить доступ строки. */
    public function actionAssignRow(string $purpose)
    {
        $this->requirePost();
        $req = Yii::$app->request;
        $errors = StorageAssignments::setListRow($purpose, (int) $req->post('profile_id'), (int) $req->post('access_id') ?: null);
        $label = StoragePurposes::get($purpose)['label'] ?? $purpose;
        Yii::$app->session->setFlash($errors === [] ? 'success' : 'danger', $errors === [] ? "«{$label}»: сохранено." : "«{$label}»: " . implode(' ', $errors));

        return $this->redirect(['assignments']);
    }

    /** Убрать хранилище из назначения-списка. */
    public function actionUnassignRow(string $purpose, int $profile)
    {
        $this->requirePost();
        $errors = StorageAssignments::removeListRow($purpose, $profile);
        $label = StoragePurposes::get($purpose)['label'] ?? $purpose;
        Yii::$app->session->setFlash($errors === [] ? 'success' : 'danger', $errors === [] ? "«{$label}»: хранилище убрано." : "«{$label}»: " . implode(' ', $errors));

        return $this->redirect(['assignments']);
    }

    /** Проверка назначения тем доступом, которым оно работает. */
    public function actionAssignTest(int $id)
    {
        $this->requirePost();
        $row = StorageAssignment::findOne($id) ?? throw new NotFoundHttpException('Назначение не найдено.');
        $def = StoragePurposes::get($row->purpose);
        if ($def === null || $row->profile === null) {
            throw new NotFoundHttpException('Назначение не найдено.');
        }
        $errors = StorageAssignments::check($def, $row->profile, $row->access);
        if ($errors === []) {
            if ($def['for'] === 'other' && ($row->access === null || StorageProfileConfig::driver((string) $row->profile->driver) === 'local')) {
                Yii::$app->session->setFlash('success', '«' . $def['label'] . '»: проверить отсюда нельзя (права роли сервера другой стороны или ключ подписи) — настройки в порядке.');

                return $this->redirect(['assignments']);
            }
            $errors = StorageAssignments::probe($def, $row->profile, $row->access);
        }
        Yii::$app->session->setFlash($errors === [] ? 'success' : 'danger', '«' . $def['label'] . '», «' . $row->profile->name . '»: ' . ($errors === [] ? 'проверка пройдена.' : implode(' ', $errors)));

        return $this->redirect(['assignments']);
    }

    /** @return array{ok:bool,lines:string[]} */
    private function probe(StorageProfile $p, ?StorageAccess $access, string $mode): array
    {
        StorageRegistry::reset();
        try {
            $s = StorageRegistry::build($p, $access);

            return $mode === StorageAccess::WRITE ? StorageTester::run($s) : StorageTester::runRead($s);
        } catch (\Throwable $e) {
            return ['ok' => false, 'lines' => [$e->getMessage()]];
        }
    }

    private function requirePost(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }

    private function find(int $id): StorageProfile
    {
        return StorageProfile::findOne($id) ?? throw new NotFoundHttpException('Хранилище не найдено.');
    }

    private function findAccess(int $id): StorageAccess
    {
        return StorageAccess::findOne($id) ?? throw new NotFoundHttpException('Доступ не найден.');
    }
}
