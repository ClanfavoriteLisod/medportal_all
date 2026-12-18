<?php

namespace backend\controllers;

use common\components\mis\MisUserSyncService;
use common\models\Branch;
use common\models\MisImportState;
use common\models\MisUser;
use Medportal\Core\Models\AuditLog;
use common\models\StaffBranchId;
use Medportal\Core\Models\User;
use Yii;
use yii\data\ActiveDataProvider;
use yii\helpers\ArrayHelper;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Пользователи МИС подразделений (справочник, обновляется раз в сутки командой/воркером) и их сопоставление с учётными
 * записями системы (А-20, А-21). Доступ — право manageSystem (общие правила в SecuredController).
 */
class MisUserController extends SecuredController
{
    public function actionIndex(?int $branch = null, string $q = '', string $show = 'all')
    {
        $query = MisUser::find()->with(['branch', 'staff.user.profile'])->orderBy(['branch_id' => SORT_ASC, 'full_name' => SORT_ASC]);
        if ($branch) {
            $query->andWhere(['branch_id' => $branch]);
        }
        $q = trim($q);
        if ($q !== '') {
            // каждое слово запроса должно найтись в ФИО (с учётом латинских «двойников» кириллицы и і/и, ї/и, є/е), логине или ключе МИС
            foreach (preg_split('/\s+/u', $q) as $word) {
                $folded = self::fold($word);
                $n = count($query->params);
                $query->andWhere(['or', self::foldedNameSql() . " LIKE :fw$n", ['like', 'login', $word], ['like', 'mis_id', $word]], [":fw$n" => '%' . addcslashes($folded, '%_\\') . '%']);
            }
        }
        if ($show === 'unlinked') {
            $query->andWhere(['active' => 1])->andWhere(['not exists', StaffBranchId::find()->where('{{%staff_branch_id}}.branch_id = {{%mis_user}}.branch_id AND {{%staff_branch_id}}.mis_staff_id = {{%mis_user}}.mis_id')]);
        } elseif ($show === 'inactive') {
            $query->andWhere(['active' => 0]);
        } elseif ($show === 'linked') {
            $query->andWhere(['exists', StaffBranchId::find()->where('{{%staff_branch_id}}.branch_id = {{%mis_user}}.branch_id AND {{%staff_branch_id}}.mis_staff_id = {{%mis_user}}.mis_id')]);
        }
        $provider = new ActiveDataProvider(['query' => $query, 'pagination' => ['pageSize' => 50]]);

        $users = ArrayHelper::map(User::find()->with('profile')->orderBy('username')->all(), 'id', fn (User $u) => $u->displayName . ' (' . $u->username . ')');
        $branches = ArrayHelper::map(Branch::find()->where(['<>', 'mis_type', 'none'])->orderBy('id')->all(), 'id', 'name');
        $states = ArrayHelper::index(MisImportState::find()->all(), 'branch_id');

        return $this->render('index', compact('provider', 'users', 'branches', 'states', 'branch', 'q', 'show'));
    }

    /** Латиница, похожая на кириллицу, и украинские буквы приводятся к одному виду: в МИС имена вводят по-разному. */
    private const FOLD = [
        'a' => 'а', 'c' => 'с', 'e' => 'е', 'o' => 'о', 'p' => 'р', 'x' => 'х', 'y' => 'у', 'k' => 'к', 'h' => 'н', 'm' => 'м', 't' => 'т', 'b' => 'в', 'i' => 'и',
        'і' => 'и', 'ї' => 'и', 'є' => 'е', 'ё' => 'е', 'ы' => 'и', 'ґ' => 'г', "'" => '', '’' => '', 'ʼ' => '',
    ];

    private static function fold(string $s): string
    {
        return strtr(mb_strtolower($s), self::FOLD);
    }

    /** То же приведение на стороне БД (REPLACE чувствителен к регистру, поэтому поле сначала приводится к нижнему). */
    private static function foldedNameSql(): string
    {
        $expr = 'LOWER(full_name)';
        foreach (self::FOLD as $from => $to) {
            $expr = "REPLACE($expr, " . Yii::$app->db->quoteValue($from) . ', ' . Yii::$app->db->quoteValue($to) . ')';
        }

        return $expr;
    }

    /** Сопоставляет пользователя МИС с учётной записью; пациентам, у которых он указан администратором, администратор проставляется. */
    public function actionLink()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $misUser = MisUser::findOne((int) Yii::$app->request->post('id')) ?? throw new NotFoundHttpException('Пользователь МИС не найден.');
        $userId = (int) Yii::$app->request->post('user_id');
        if ($userId > 0) {
            $row = new StaffBranchId(['user_id' => $userId, 'branch_id' => $misUser->branch_id, 'mis_staff_id' => $misUser->mis_id]);
            if ($row->save()) {
                $n = MisUserSyncService::backfillAdmins((int) $misUser->branch_id);
                Yii::$app->session->setFlash('success', 'Сопоставлено.' . ($n > 0 ? " Пациентов подразделения, закреплённых за сопоставленными администраторами: $n." : ''));
            } else {
                Yii::$app->session->setFlash('danger', implode(' ', $row->getFirstErrors()));
            }
        } else {
            Yii::$app->session->setFlash('danger', 'Выберите сотрудника.');
        }

        return $this->redirect(Yii::$app->request->referrer ?: ['index']);
    }

    /**
     * Телефон администратора для связи с пациентами: хранится на карточке пользователя МИС (одна запись на подразделение и сотрудника).
     * Пациентам с кабинетом, у которых он указан администратором, сразу уходит на портал (AdminContactSync). Пустое значение убирает номер.
     */
    public function actionPhone()
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
        $m = MisUser::findOne((int) Yii::$app->request->post('id')) ?? throw new NotFoundHttpException('Пользователь МИС не найден.');
        $raw = trim((string) Yii::$app->request->post('contact_phone'));
        $new = $raw === '' ? null : MisUser::normalizePhone($raw);
        if ($raw !== '' && $new === null) {
            Yii::$app->session->setFlash('danger', 'Телефон: от 9 до 15 цифр, например +380501234567.');

            return $this->redirect(Yii::$app->request->referrer ?: ['index']);
        }
        $old = $m->contact_phone;
        if ($old !== $new) {
            $m->updateAttributes(['contact_phone' => $new, 'updated_at' => time()]);
            AuditLog::log('mis_user', $m->id, AuditLog::ACTION_UPDATE, ['phone' => [$old, $new]]);
            // updateAttributes событий не даёт — пациентам этого администратора с кабинетом контакт уходит сразу
            $sent = \common\components\sync\AdminContactSync::misStaff((int) $m->branch_id, (string) $m->mis_id);
        }
        Yii::$app->session->setFlash('success', ($new === null ? 'Телефон убран.' : 'Телефон сохранён: ' . $new . '.') . (isset($sent) && $sent > 0 ? " Порталу передано пациентов с кабинетом: $sent." : ''));

        return $this->redirect(Yii::$app->request->referrer ?: ['index']);
    }
}
