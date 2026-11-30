<?php

namespace backend\controllers;

use common\components\storage\StorageProfileConfig;
use common\components\storage\StorageRegistry;
use common\components\storage\StorageTester;
use common\components\storage\StorageUsage;
use common\components\sync\PortalPublisher;
use common\models\StorageProfile;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;

/**
 * Хранилище файлов: профили (Amazon S3 или локальный диск), активный профиль для новых выгрузок, проверка подключения. Архивы и документы помнят профиль, в который
 * выгружены, поэтому после смены активного старые записи продолжают скачиваться и удаляться. Секретный ключ хранится зашифрованным и в форме не показывается.
 * Доступ — право manageSystem (общие правила в SecuredController); изменяющие действия — только POST (проверка в действии).
 */
class StorageController extends SecuredController
{
    /** Список профилей хранилищ с числом архивов и документов в каждом. */
    public function actionIndex()
    {
        $usage = StorageUsage::counts();

        return $this->render('index', [
            'profiles' => StorageProfile::find()->orderBy(['is_active' => SORT_DESC, 'id' => SORT_ASC])->all(),
            'usage' => $usage,
            'legacy' => Yii::$app->has('storage'),
        ]);
    }

    /** Новый профиль хранилища (по умолчанию S3, шифрование AES256); сохранение — общая форма `form()`. */
    public function actionCreate()
    {
        return $this->form(new StorageProfile(['purpose' => 'main', 'driver' => 's3', 'encryption' => 'AES256', 'region' => 'eu-central-1', 'is_active' => 0, 'path_style' => 0]), 'Профиль создан.');
    }

    /** Правка профиля хранилища; пустой секрет — прежний сохраняется. */
    public function actionUpdate(int $id)
    {
        return $this->form($this->find($id), 'Изменения сохранены.');
    }

    private function form(StorageProfile $model, string $ok)
    {
        if (Yii::$app->request->isPost && $model->load(Yii::$app->request->post())) {
            $isNew = $model->isNewRecord;
            $old = $isNew ? null : $model->getOldAttribute('code');
            if (!$isNew && $old !== $model->code && $this->hasRecords($old)) {
                $model->addError('code', 'Код нельзя менять: к профилю привязаны архивы или документы.');
            }
            $errors = $model->validateForm();
            if (!$isNew) {
                $other = StorageProfile::find()->where(['code' => $model->code])->andWhere(['<>', 'id', $model->id])->exists();
            } else {
                $other = StorageProfile::find()->where(['code' => $model->code])->exists();
            }
            if ($other) {
                $errors[] = 'Профиль с таким кодом уже есть.';
            }
            $pk = trim((string) $model->portal_access_key);
            if ($pk !== '' && ($model->newPortalSecret === null || $model->newPortalSecret === '') && ($model->portal_secret === null || $model->portal_secret === '')) {
                $errors[] = 'Для ключа портала нужен и секретный ключ.';
            }
            if ($pk !== '' && $pk === trim((string) $model->access_key)) {
                $errors[] = 'Ключ портала должен отличаться от ключа клиники: порталу нужен отдельный ключ только на чтение.';
            }
            if ($model->driver === 'r2' && $pk === '' && (int) $model->portal_sync === 1) {
                $errors[] = 'Для R2 порталу нужен свой ключ (только чтение): прав роли сервера у R2 нет.';
            }
            foreach ($errors as $e) {
                $model->addError('code', $e);
            }
            if (!$model->hasErrors() && $model->save(false)) {
                StorageRegistry::reset();
                if ($old !== null && $old !== $model->code) {
                    PortalPublisher::storageDeleted((string) $old);
                }
                if ($isNew && (int) StorageProfile::find()->where(['purpose' => $model->purpose])->count() === 1) {
                    StorageProfile::updateAll(['is_active' => 1], ['id' => $model->id]); // первый профиль назначения сразу активный
                    $model->is_active = 1;
                }
                PortalPublisher::storageProfile($model);
                Yii::$app->session->setFlash('success', $ok);

                return $this->redirect(['index']);
            }
        }

        return $this->render('form', ['model' => $model, 'drivers' => StorageProfileConfig::DRIVERS, 'purposes' => StorageProfileConfig::PURPOSES, 'encryptions' => StorageProfileConfig::ENCRYPTION]);
    }

    /** Сделать профиль активным: в него пойдут НОВЫЕ выгрузки; прежние записи остаются в своих хранилищах. */
    public function actionActivate(int $id)
    {
        $this->requirePost();
        $p = $this->find($id);
        $r = $this->probe($p);
        if (!$r['ok']) {
            Yii::$app->session->setFlash('danger', 'Профиль не сделан активным: проверка подключения не пройдена (' . implode('; ', $r['lines']) . ').');

            return $this->redirect(['index']);
        }
        StorageProfile::updateAll(['is_active' => 0], ['purpose' => $p->purpose]); // активный профиль — свой для основного хранилища и для буфера
        StorageProfile::updateAll(['is_active' => 1], ['id' => $p->id]);
        foreach (StorageProfile::find()->where(['purpose' => $p->purpose])->all() as $same) {
            PortalPublisher::storageProfile($same); // портал узнаёт, какой профиль назначения теперь активный
        }
        \common\models\AuditLog::log('storage_profile', $p->id, \common\models\AuditLog::ACTION_UPDATE, ['is_active' => [0, 1]]);
        Yii::$app->session->setFlash('success', $p->purpose === 'buffer' ? 'Активный буфер: «' . $p->name . '». Новые отправки пациентов пойдут туда.' : 'Активное хранилище: «' . $p->name . '». Новые выгрузки идут туда, прежние архивы и документы остаются в своих хранилищах и продолжают работать.');

        return $this->redirect(['index']);
    }

    /**
     * Выключить активный профиль: новые выгрузки перестают идти в хранилище и завершаются ошибкой (для буфера пациент не видит «Отправить своё»).
     * Прежние архивы и документы по-прежнему скачиваются, проверяются и удаляются из своих хранилищ. Включить обратно — «Сделать активным».
     */
    public function actionDeactivate(int $id)
    {
        $this->requirePost();
        $p = $this->find($id);
        if ((int) $p->is_active !== 1) {
            return $this->redirect(['index']);
        }
        StorageProfile::updateAll(['is_active' => 0], ['id' => $p->id]);
        StorageRegistry::reset();
        foreach (StorageProfile::find()->where(['purpose' => $p->purpose])->all() as $same) {
            PortalPublisher::storageProfile($same); // портал узнаёт, что активного профиля больше нет
        }
        \common\models\AuditLog::log('storage_profile', $p->id, \common\models\AuditLog::ACTION_UPDATE, ['is_active' => [1, 0]]);
        Yii::$app->session->setFlash('success', $p->purpose === 'buffer' ? 'Буфер «' . $p->name . '» выключен: пациенты не смогут отправлять свои файлы.' : 'Хранилище «' . $p->name . '» выключено: новые выгрузки не идут и завершаются ошибкой. Прежние записи продолжают работать.');

        return $this->redirect(['index']);
    }

    /** Только POST: проверка подключения профиля (`StorageTester::run`: запись, чтение, сверка, удаление тестового объекта), результат — в сообщении. */
    public function actionTest(int $id)
    {
        $this->requirePost();
        $p = $this->find($id);
        $r = $this->probe($p);
        Yii::$app->session->setFlash($r['ok'] ? 'success' : 'danger', 'Проверка «' . $p->name . '»: ' . implode('; ', $r['lines']));

        return $this->redirect(['index']);
    }

    /** Привязать записи без хранилища (созданные до профилей, лежат в хранилище из файла настроек) к профилю — когда профиль описывает то же хранилище. */
    public function actionAdopt(int $id)
    {
        $this->requirePost();
        $p = $this->find($id);
        if ($p->purpose !== 'main') {
            Yii::$app->session->setFlash('danger', 'Прежние записи можно привязать только к профилю основного хранилища.');

            return $this->redirect(['index']);
        }
        $n = StorageUsage::adopt((string) $p->code);
        \common\models\AuditLog::log('storage_profile', $p->id, \common\models\AuditLog::ACTION_RUN, ['adopt' => [null, "привязано записей без хранилища: $n"]]);
        Yii::$app->session->setFlash('success', "К профилю «{$p->name}» привязано записей: $n.");

        return $this->redirect(['index']);
    }

    /** Удаление профиля. Нельзя удалить активный профиль и профиль, к которому привязаны архивы или документы. */
    public function actionDelete(int $id)
    {
        $p = $this->find($id);
        if ((int) $p->is_active === 1) {
            Yii::$app->session->setFlash('danger', 'Активный профиль удалить нельзя: сначала выключите его или сделайте активным другой.');
        } elseif ($this->hasRecords((string) $p->code)) {
            Yii::$app->session->setFlash('danger', 'К профилю привязаны архивы или документы: удалять его нельзя, иначе они станут недоступны.');
        } else {
            $p->delete();
            StorageRegistry::reset();
            PortalPublisher::storageDeleted((string) $p->code);
            Yii::$app->session->setFlash('success', 'Профиль удалён.');
        }

        return $this->redirect(['index']);
    }

    /** @return array{ok:bool,lines:string[]} */
    private function probe(StorageProfile $p): array
    {
        StorageRegistry::reset();
        try {
            return StorageTester::run(StorageRegistry::forCode((string) $p->code));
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
        return StorageProfile::findOne($id) ?? throw new NotFoundHttpException('Профиль не найден.');
    }

    /** Есть ли записи, привязанные к профилю (по коду). */
    private function hasRecords(?string $code): bool
    {
        if ($code === null || $code === '') {
            return false;
        }
        $u = StorageUsage::counts()[$code] ?? null;

        return $u !== null && ($u['archives'] + $u['documents']) > 0;
    }
}
