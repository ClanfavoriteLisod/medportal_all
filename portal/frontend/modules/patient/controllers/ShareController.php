<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\PatientAuth;
use common\components\portal\ShareAuth;
use Medportal\PortalLink\Sync\AccessKey;
use Medportal\PortalLink\Sync\EventApi;
use Medportal\PortalLink\Sync\LinkKeyBox;
use Medportal\PortalLink\Models\PortalEvent;
use common\models\Study;
use common\models\StudyShare;
use Yii;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * «Поділитися»: модальное окно у пациента (состояние, «Відкрити доступ», «Скопіювати посилання», «Закрити доступ»). У исследования одна действующая ссылка: она
 * живёт настроенное число дней (share.days), но не дольше срока хранения исследования на портале; её можно копировать повторно, пока она действует (ключ хранится
 * зашифрованным). Клиника получает ссылку событием share.created (ключ — в конверте LinkKeyBox, стирается после получения) и показывает её мед.администратору.
 */
class ShareController extends SecuredController
{
    private const MAX_CREATED_PER_DAY = 20;

    public function actionState(string $uid)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $study = $this->ownStudy($uid);

        return $this->state($study, $this->activeShare($study));
    }

    public function actionOpenAccess(string $uid)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $study = $this->ownStudy($uid);
        $patient = PatientAuth::current();
        $share = $this->activeShare($study);
        if ($share !== null) {
            return $this->state($study, $share);
        }
        if (!ShareAuth::enabled() || !$this->shareable($study)) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Поделиться этим исследованием сейчас нельзя.')] + $this->state($study, null);
        }
        $now = time();
        $expires = min($now + ShareAuth::days() * 86400, $study->expires_at !== null ? (int) $study->expires_at : PHP_INT_MAX);
        if ($expires <= $now + 60) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Срок хранения исследования почти истёк: поделиться им уже нельзя.')] + $this->state($study, null);
        }
        if (StudyShare::find()->where(['patient_id' => $patient->id, 'source' => 'patient'])->andWhere(['>=', 'created_at', $now - 86400])->count() >= self::MAX_CREATED_PER_DAY) {
            return ['ok' => false, 'message' => Yii::t('portal', 'Слишком много новых ссылок за сутки. Попробуйте завтра.')] + $this->state($study, null);
        }
        // ссылки прежнего вида (без сохранённого ключа) закрываем: у исследования должна быть одна копируемая ссылка
        StudyShare::updateAll(['revoked_at' => $now], ['patient_id' => $patient->id, 'study_uid' => $study->study_uid, 'source' => 'patient', 'revoked_at' => null]); // ссылку клиники не трогаем
        $key = AccessKey::generate();
        $share = new StudyShare(['patient_id' => (int) $patient->id, 'study_uid' => (string) $study->study_uid, 'key_hash' => AccessKey::hash($key), 'created_at' => $now, 'expires_at' => $expires]);
        $share->setKey($key);
        $share->save(false);
        $keys = (array) (Yii::$app->params['clinicApi']['keys'] ?? []);
        $keyId = (string) array_key_last($keys);
        PortalEvent::action(EventApi::TYPE_SHARE_CREATED, (int) $patient->id, (string) $study->study_uid, ['share' => $share->tag(), 'until' => $expires]
            + ($keyId !== '' ? ['sealed' => LinkKeyBox::seal($key, $keyId, (string) $keys[$keyId])] : []));

        return $this->state($study, $share);
    }

    public function actionCloseAccess(string $uid)
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $study = $this->ownStudy($uid);
        $patient = PatientAuth::current();
        // закрывает только ссылки пациента: ссылка клиники (буклет, QR) постоянная, её пациент не закрывает (spec/GUEST-LINKS.md)
        foreach (StudyShare::find()->where(['patient_id' => $patient->id, 'study_uid' => $study->study_uid, 'source' => 'patient', 'revoked_at' => null])->andWhere(['>', 'expires_at', time()])->all() as $sh) {
            $sh->updateAttributes(['revoked_at' => time()]);
            PortalEvent::action(EventApi::TYPE_SHARE_REVOKED, (int) $patient->id, (string) $study->study_uid, ['share' => $sh->tag()]);
        }

        return $this->state($study, null);
    }

    /** Действующая ссылка с сохранённым ключом (прежние без ключа не считаются). */
    private function activeShare(Study $study): ?StudyShare
    {
        $patient = PatientAuth::current();
        $share = StudyShare::find()->where(['patient_id' => $patient->id, 'study_uid' => $study->study_uid, 'source' => 'patient', 'revoked_at' => null])
            ->andWhere(['>', 'expires_at', time()])->andWhere(['IS NOT', 'key_enc', null])->orderBy(['id' => SORT_DESC])->one();

        return $share !== null && $share->key() !== null ? $share : null;
    }

    /** @return array<string,mixed> */
    private function state(Study $study, ?StudyShare $share): array
    {
        $enabled = ShareAuth::enabled();

        return [
            'ok' => true,
            'enabled' => $enabled,
            'ready' => $this->shareable($study),
            'open' => $share !== null,
            'url' => $share !== null ? ShareAuth::url(Yii::$app->request->hostInfo, (string) $share->key()) : null,
            'until' => $share !== null ? date('d-m-Y', (int) $share->expires_at) : null,
            'days' => ShareAuth::days(),
        ];
    }

    private function ownStudy(string $uid): Study
    {
        $patient = PatientAuth::current();

        return Study::findOne(['study_uid' => $uid, 'patient_id' => $patient->id]) ?? throw new NotFoundHttpException(Yii::t('portal', 'Страница не найдена.'));
    }

    /** Делиться можно готовым исследованием, у которого не истёк срок хранения. */
    private function shareable(Study $s): bool
    {
        return $s->status === 'ready' && $s->archive_key !== null && $s->archive_key !== '' && ($s->expires_at === null || (int) $s->expires_at > time());
    }
}
