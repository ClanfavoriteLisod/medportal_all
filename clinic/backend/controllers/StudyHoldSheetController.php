<?php

namespace backend\controllers;

use common\components\hold\StudyHoldActions;
use common\components\hold\StudyHoldSheetCheck;
use common\models\StudyHoldSheet;
use Medportal\GoogleSheets\ServiceAccount;
use Medportal\GoogleSheets\SheetException;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Таблица врачей Google Sheets модуля «Выдача после разрешения» (spec/STUDY-HOLD.md): состояние чтения, адрес сервисного аккаунта
 * (с ним нужно «поделиться» таблицей) и «Проверить подключение» — прочитать таблицу сейчас и показать найденные колонки и первые строки
 * (ничего не меняет). Настройки — Модули → «Выдача после разрешения».
 */
class StudyHoldSheetController extends SecuredController
{
    public function actionIndex()
    {
        $email = null;
        $keyError = null;
        $key = (string) Yii::$app->settings->get('study_hold.sheet_key');
        if (trim($key) !== '') {
            try {
                $email = ServiceAccount::fromJson($key)->email;
            } catch (SheetException $e) {
                $keyError = $e->getMessage();
            }
        }

        return $this->render('index', [
            'configured' => StudyHoldSheetCheck::configured(), 'state' => StudyHoldSheet::state(), 'email' => $email, 'keyError' => $keyError,
            'waiting' => StudyHoldActions::anyWaitingStep(), 'check' => null, 'checkError' => null,
        ]);
    }

    /** Прочитать таблицу сейчас (кнопка): нужные колонки целиком, показ — последние 10 строк. Разрешения не ставит. */
    public function actionCheck()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException();
        }
        $check = null;
        $error = null;
        try {
            $check = StudyHoldSheetCheck::read();
        } catch (SheetException $e) {
            $error = $e->getMessage();
        }
        $email = null;
        try {
            $email = ServiceAccount::fromJson((string) Yii::$app->settings->get('study_hold.sheet_key'))->email;
        } catch (SheetException $e) {
        }

        return $this->render('index', [
            'configured' => StudyHoldSheetCheck::configured(), 'state' => StudyHoldSheet::state(), 'email' => $email, 'keyError' => null,
            'waiting' => StudyHoldActions::anyWaitingStep(), 'check' => $check, 'checkError' => $error,
        ]);
    }
}
