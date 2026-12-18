<?php

namespace backend\controllers;

use common\models\Branch;
use common\models\MisImportState;
use common\models\PatientMisCard;
use common\models\StaffBranchId;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Yii;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use Medportal\Core\Backend\SecuredController;

/**
 * Подразделения (А-21): главная клиника и любое число филиалов с их подключением к МИС. Всё хранится в БД и
 * правится здесь: ничего не зашито в код и конфигурацию. Пароль МИС хранится зашифрованным и в форме не показывается.
 * Доступ — право manageSystem (общие правила в SecuredController).
 */
class BranchController extends SecuredController
{
    public function actionIndex()
    {
        $branches = Branch::find()->orderBy(['id' => SORT_ASC])->all();
        $archiveCards = array_map('intval', PatientMisCard::find()->select(['n' => 'COUNT(*)', 'branch_id'])->where(['branch_id' => Branch::archiveIdsQuery()])->groupBy('branch_id')->indexBy('branch_id')->column());
        $states = [];
        foreach (MisImportState::find()->all() as $state) {
            $states[(int) $state->branch_id] = $state;
        }

        return $this->render('index', ['branches' => $branches, 'states' => $states, 'archiveCards' => $archiveCards]);
    }

    public function actionCreate()
    {
        $model = new Branch(['active' => 1, 'import_enabled' => 1, 'mis_type' => 'none', 'mis_charset' => 'none', 'is_main' => Branch::find()->exists() ? 0 : 1]);

        return $this->save($model, 'Подразделение добавлено.');
    }

    public function actionUpdate(int $id)
    {
        return $this->save($this->find($id), 'Изменения сохранены.');
    }

    /**
     * Проверка подключения: читает первые карточки, ничего не пишет в базу. Выполняется ОТДЕЛЬНЫМ процессом (php yii mis/probe),
     * а не внутри запроса веб-сервера: драйверы МИС (FreeTDS, ODBC) — внешние библиотеки, и при сбое они способны уронить
     * процесс Apache (браузер увидит пустой ответ). Здесь падение процесса проверки превращается в понятное сообщение.
     */
    public function actionTest(int $id)
    {
        $this->post();
        $branch = $this->find($id);
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process([$php, $root . '/yii', 'mis/probe', (string) $id, '3'], $root, null, null, 90);
        try {
            $process->run();
        } catch (\Throwable $e) {
            Yii::$app->session->setFlash('danger', "«{$branch->name}»: проверка не завершилась за 90 секунд или не запустилась (" . $e->getMessage() . '). Проверьте доступность сервера МИС.');

            return $this->redirect(['index']);
        }
        $out = trim($process->getOutput());
        $err = trim($process->getErrorOutput());
        if ($process->isSuccessful()) {
            $lines = array_values(array_filter(explode("\n", $out), static fn ($l) => trim($l) !== ''));
            $sample = $lines[1] ?? 'карточек пока нет';
            Yii::$app->session->setFlash('success', "«{$branch->name}»: подключение работает. " . ($lines[0] ?? '') . ' Пример: ' . mb_strimwidth(trim($sample), 0, 220, '…') . ' Проверьте, что ФИО читаются без «кракозябр».');
        } elseif ($process->hasBeenSignaled() || in_array($process->getExitCode(), [139, 134, 138], true)) {
            Yii::$app->session->setFlash('danger', "«{$branch->name}»: драйвер МИС аварийно завершил процесс (код {$process->getExitCode()}, вероятно segmentation fault в FreeTDS/ODBC). Проверьте источник вне PHP (isql -v ИМЯ_ИСТОЧНИКА), версию TDS в /etc/odbc.ini, при необходимости используйте строку dblib: вместо odbc: (docs/MIS-IMPORT.md).");
        } else {
            $text = $err !== '' ? $err : $out;
            Yii::$app->session->setFlash('danger', "«{$branch->name}»: " . mb_strimwidth(trim(preg_replace('/^Ошибка:\s*/u', '', $text)), 0, 500, '…'));
        }

        return $this->redirect(['index']);
    }

    /**
     * «Связать с архивом» (spec/MIS-ARCHIVE.md): полный проход архивной МИС отдельным фоновым процессом (`php yii mis/archive`),
     * запрос веб-сервера не ждёт. Итог — в колонке «Последний запуск».
     */
    public function actionArchive(int $id)
    {
        $this->post();
        $branch = $this->find($id);
        if ($branch->archive_of === null || !$branch->hasMisSource()) {
            Yii::$app->session->setFlash('danger', "«{$branch->name}»: это не архивная МИС или не настроено подключение.");

            return $this->redirect(['index']);
        }
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        Process::fromShellCommandline('setsid nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($root . '/yii') . ' mis/archive ' . (int) $id . ' > /dev/null 2>&1 &', $root)->run();
        Yii::$app->session->setFlash('success', "«{$branch->name}»: связь с архивом запущена в фоне. Итог появится в колонке «Последний запуск» (обновите страницу).");

        return $this->redirect(['index']);
    }

    public function actionDelete(int $id)
    {
        $this->post();
        $branch = $this->find($id);
        if (PatientMisCard::find()->where(['branch_id' => $id])->exists() || StaffBranchId::find()->where(['branch_id' => $id])->exists()) {
            Yii::$app->session->setFlash('danger', 'Удалить нельзя: у подразделения есть карточки пациентов или идентификаторы сотрудников. Отключите его (снимите «активно»).');

            return $this->redirect(['index']);
        }
        $branch->delete();
        Yii::$app->session->setFlash('success', 'Подразделение удалено.');

        return $this->redirect(['index']);
    }

    private function save(Branch $model, string $message)
    {
        if (Yii::$app->request->isPost && $model->load(Yii::$app->request->post())) {
            if ($model->save()) {
                Yii::$app->session->setFlash('success', $message);

                return $this->redirect(['index']);
            }
        }
        $model->newPassword = null; // пароль в форму не возвращаем

        return $this->render('form', ['model' => $model]);
    }

    private function find(int $id): Branch
    {
        return Branch::findOne($id) ?? throw new NotFoundHttpException('Подразделение не найдено.');
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
