<?php
// namespace frontend\modules\patientapi\controllers

namespace frontend\modules\patientapi\controllers;

use common\components\action\ActionException;
use Medportal\PortalIntake\File\PacsQueue;
use Yii;
use yii\web\HttpException;

/**
 * Очередь исследований от пациентов для внешней программы загрузки в PACS (см. PacsQueue и docs/QUEUE-API.md).
 * GET /queue/uploads — список (?patient=ИД в МИС — только этого пациента); GET …/<id>/file — архив; POST …/<id>/claim | release | done | fail — взять, вернуть, готово, ошибка.
 * claim выдаёт номер закрепления; release / done / fail — только с ним (X-Claim), spec/AUDIT-FIXES.md 4.22.
 * Ключ patient_api.token обязателен (пустая настройка закрывает адрес).
 */
class QueueController extends SecuredController
{
    protected function postActions(): array
    {
        return ['claim', 'release', 'done', 'fail'];
    }

    protected function tokenRequired(): bool
    {
        return true;
    }

    public function actionIndex()
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        $items = PacsQueue::items((bool) Yii::$app->request->get('claimed'), (string) Yii::$app->request->get('patient', ''));

        return ['total' => count($items), 'items' => $items];
    }

    public function actionFile(int $id)
    {
        return $this->run_(static function () use ($id) {
            $path = PacsQueue::file(PacsQueue::find($id));
            @set_time_limit(0);
            $u = PacsQueue::find($id);

            return Yii::$app->response->sendFile($path, $u->fileName(), ['inline' => false]); // Range поддерживается: докачка
        });
    }

    public function actionClaim(int $id)
    {
        return $this->run_(function () use ($id) {
            $u = PacsQueue::find($id);
            $claim = PacsQueue::claim($u, $this->client(), $this->claim());

            return PacsQueue::item($u) + ['claim' => $claim]; // номер закрепления: done / fail / release — только с ним
        });
    }

    public function actionRelease(int $id)
    {
        return $this->run_(function () use ($id) {
            PacsQueue::release(PacsQueue::find($id), $this->claim());

            return ['ok' => true];
        });
    }

    public function actionDone(int $id)
    {
        return $this->run_(function () use ($id) {
            $sent = array_values(array_filter(array_map('strval', (array) Yii::$app->request->post('sent_uids', []))));
            PacsQueue::done(PacsQueue::find($id), $this->claim(), $this->client(), $sent);

            return ['ok' => true, 'status' => 'done'];
        });
    }

    public function actionFail(int $id)
    {
        return $this->run_(function () use ($id) {
            PacsQueue::fail(PacsQueue::find($id), $this->claim(), $this->client(), (string) Yii::$app->request->post('error', ''));

            return ['ok' => true, 'status' => 'accepted'];
        });
    }

    /** Номер закрепления из claim: заголовок X-Claim (или параметр claim), 32 hex; иначе пусто. */
    private function claim(): string
    {
        $c = strtolower(trim((string) Yii::$app->request->headers->get('X-Claim', Yii::$app->request->post('claim', Yii::$app->request->get('claim', '')))));

        return preg_match('/^[0-9a-f]{32}$/', $c) === 1 ? $c : '';
    }

    /** Имя программы/компьютера (для журнала и карточки): заголовок X-Client (или параметр client), до 64 знаков; без него — «unknown». */
    private function client(): string
    {
        $c = trim((string) Yii::$app->request->headers->get('X-Client', Yii::$app->request->post('client', Yii::$app->request->get('client', ''))));

        return $c === '' ? 'unknown' : mb_substr(preg_replace('/[^\p{L}\p{N} ._-]/u', '', $c) ?? '', 0, 64);
    }

    /** Исключение действия → ответ с кодом HTTP. */
    private function run_(callable $f)
    {
        try {
            return $f();
        } catch (ActionException|\Medportal\PortalIntake\ActionException $e) {
            throw new HttpException((int) $e->status, $e->getMessage());
        }
    }
}
