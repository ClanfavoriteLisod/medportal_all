<?php

namespace console\controllers;

use common\components\mis\MisImportService;
use common\components\mis\MisUserSyncService;
use common\models\Branch;
use common\models\MisImportState;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Импорт карточек пациентов из МИС (А-19).
 *
 *   php yii mis/probe 1                  # прочитать 3 карточки подразделения 1 и показать (проверка подключения и кодировки; ничего не пишет)
 *   php yii mis/branches                 # подразделения и их источники МИС
 *   php yii mis/import 2                 # один запуск импорта для подразделения 2 (с водяного знака)
 *   php yii mis/import 1 --full          # первичная загрузка/полная сверка с самого начала
 *   php yii mis/import 1 --full --limit=100   # тестовый импорт: ровно не больше 100 записей, ПИШЕТ их в базу
 *   php yii mis/import 1 --full --budget=0 --batch=1000   # первичная загрузка вручную: без предела времени, страницы по 1000
 *   (прервали Ctrl+C — продолжайте БЕЗ --full: водяной знак сохранён после каждой страницы)
 *   php yii mis/probe 1 20               # тестовое чтение 20 карточек без записи в базу
 *   php yii mis/users 2                  # обновить справочник пользователей МИС подразделения 2 (без номера — всех)
 *   php yii mis/users 2 --dry            # только прочитать и показать, ничего не писать
 *   php yii mis/state                    # состояние по подразделениям
 *   php yii mis/merges [2]               # объединения карточек в МИС: прочитать новые и обработать (spec/PATIENT-MERGE.md, 16)
 *   php yii mis/merges --retry           # то же, и «не удалось» — заново
 *   php yii mis/low-moid                 # служебные карточки главной клиники (MOID меньше mis.import_min_moid): что будет удалено
 *   php yii mis/low-moid --delete        # удалить: персону целиком (кабинет, портал, файлы, записи); есть другие карточки — только эту карточку
 *   php yii mis/repair-text --dry        # показать записи, где текст испорчен кодировкой («Òåðíîïiëüñüêà»), и во что они превратятся
 *   php yii mis/repair-text              # исправить их в базе (карточки в МИС и персоны); МИС при этом не читается
 *
 * Разведка документов (Doctor Eleks, только чтение — ничего не пишет):
 *   php yii mis/doc-probe 1                                   # таблицы с похожими именами (коммуникации, документы…) и все большие поля базы
 *   php yii mis/doc-probe 1 --patient=12345                   # + последние строки таблиц «коммуникаций» этого пациента (ключ МИС, см. mis/probe)
 *   php yii mis/doc-probe 1 --card=67295                      # то же по нашему ИД пациента (ключ МИС — из его карточки этого подразделения)
 *   php yii mis/doc-probe 1 --table=dbo.Communication --patient=12345 --limit=10    # поля таблицы и строки; двоичное — попытка распаковать deflate
 *   php yii mis/doc-probe 1 --table=dbo.Document --where="DocumentID = 777"          # своё условие (без «;»)
 *   php yii mis/doc-probe 1 --words=merge,union,dupl                # таблицы и поля с такими словами в имени (например, как МИС объединяет дубли пациентов)
 *   php yii mis/doc-probe 1 --table=dbo.Patient --where="PatientHistoryNumber IN ('102','53323')"   # все поля двух карточек — сравнить
 */
class MisController extends Controller
{
    /** @var bool с самого начала */
    public $full = false;
    /** @var int|null предел записей за запуск */
    public $limit;
    /** @var int|null предел времени запуска, секунд (0 — без предела) */
    public $budget;
    /** @var int|null размер страницы на этот запуск */
    public $batch;
    /** @var bool только прочитать, не писать */
    public $dry = false;
    /** @var bool merges: «не удалось» — заново */
    public $retry = false;
    /** @var bool low-moid: удалить (без него — только показать) */
    public $delete = false;
    /** @var string|null doc-probe: таблица схема.имя */
    public $table;
    /** @var string|null doc-probe: ключ пациента в МИС */
    public $patient;
    /** @var int|null doc-probe: наш ИД пациента (ключ МИС — из карточки подразделения) */
    public $card;
    /** @var string|null doc-probe: своё условие WHERE */
    public $where;
    /** @var string|null doc-probe: слова через запятую — искать таблицы и поля с такими именами вместо слов о документах */
    public $words;

    public function options($actionID)
    {
        if ($actionID === 'low-moid') {
            return array_merge(parent::options($actionID), ['delete']);
        }
        if ($actionID === 'merges') {
            return array_merge(parent::options($actionID), ['retry']);
        }
        if ($actionID === 'doc-probe') {
            return array_merge(parent::options($actionID), ['table', 'patient', 'card', 'where', 'limit', 'words']);
        }

        return array_merge(parent::options($actionID), $actionID === 'import' ? ['full', 'limit', 'budget', 'batch'] : (in_array($actionID, ['users', 'repair-text', 'refresh-persons', 'fix-moid'], true) ? ['dry'] : []));
    }

    /** Завершение команды: после ODBC процесс заканчивается без останова PHP (иначе возможен Segmentation fault при закрытии соединения). */
    private function done(int $code): int
    {
        MisImportService::fastExit($code);

        return $code;
    }

    public function actionProbe(int $branchId, int $count = 3): int
    {
        $branch = Branch::findOne($branchId);
        if ($branch === null) {
            $this->stderr("Нет подразделения $branchId.\n");

            return ExitCode::DATAERR;
        }
        try {
            $page = (new MisImportService())->probe($branch, max(1, $count));
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return $this->done(ExitCode::UNSPECIFIED_ERROR);
        }
        $this->stdout("{$branch->name} ({$branch->misTypeLabel}): прочитано строк {$page->rawCount}\n");
        foreach ($page->records as $r) {
            $this->stdout(sprintf(
                "  ключ МИС %s | MOID %s | связь %s | %s | %s | пол %s | админ %s | изменён %s | жив %s | тест %s\n",
                $r->misPtId, $r->misMoid, $r->branchMoid ?? '—', $r->fullname, $r->dob ?? '—', $r->sex ?? '—', $r->adminMisId ?? '—', $r->dlc, $r->alive ? 'да' : 'нет', $r->isTest ? 'да' : 'нет'
            ));
        }
        $total = count($page->records);
        if ($total > 0) {
            $withAdmin = $withLink = $dead = $test = 0;
            foreach ($page->records as $r) {
                $withAdmin += $r->adminMisId !== null ? 1 : 0;
                $withLink += $r->branchMoid !== null ? 1 : 0;
                $dead += $r->alive ? 0 : 1;
                $test += $r->isTest ? 1 : 0;
            }
            $this->stdout("Итого из $total: с администратором $withAdmin, со связью $withLink, умерших $dead, тестовых $test.\n");
        }
        $this->stdout("Если ФИО выглядят неправильно — поправьте «Кодировку источника» подразделения (backend → Система → Подразделения).\n");

        return $this->done(ExitCode::OK);
    }

    /** Разведка документов в МИС (только чтение): см. описание класса. */
    public function actionDocProbe(int $branchId): int
    {
        $branch = Branch::findOne($branchId);
        if ($branch === null) {
            $this->stderr("Нет подразделения $branchId.\n");

            return ExitCode::DATAERR;
        }
        $patient = $this->patient !== null ? (string) $this->patient : null;
        if ($this->card !== null) {
            $c = \common\models\PatientMisCard::find()->where(['patient_id' => (int) $this->card, 'branch_id' => $branchId])->one();
            if ($c === null) {
                $this->stderr("У пациента #{$this->card} нет карточки МИС подразделения $branchId.\n");

                return ExitCode::DATAERR;
            }
            $patient = (string) $c->mis_pt_id;
            $this->stdout("Пациент #{$this->card}: ключ МИС $patient ({$c->fullname})\n");
        }
        $limit = $this->limit !== null ? (int) $this->limit : 5;
        try {
            $probe = new \common\components\mis\MisDocProbe((new MisImportService())->queryFor($branch));
            if ($this->table !== null) {
                $this->probeTable($probe, (string) $this->table, $limit, $patient);

                return $this->done(ExitCode::OK);
            }
            $words = $this->words !== null ? array_values(array_filter(array_map('trim', explode(',', (string) $this->words)))) : \common\components\mis\MisDocProbe::NAME_WORDS;
            $this->stdout("== Таблицы с похожими именами (" . implode(', ', $words) . ")\n");
            $tables = $probe->tables($words);
            foreach ($tables as $t) {
                $this->stdout(sprintf("  %-50s %10d строк\n", $t['table'], $t['rows']));
            }
            if ($this->words !== null) {
                $this->stdout("\n== Поля таблиц с такими словами в имени\n");
                foreach ($probe->columnsNamed($words) as $c) {
                    $this->stdout(sprintf("  %-50s %-36s %s\n", $c['table'], $c['column'], $c['type']));
                }

                return $this->done(ExitCode::OK);
            }
            $this->stdout("\n== Большие поля во всей базе (binary/image/text/max/xml) — где могут лежать документы\n");
            foreach ($probe->bigColumns() as $c) {
                $this->stdout(sprintf("  %-50s %-30s %s\n", $c['table'], $c['column'], $c['type']));
            }
            if ($patient !== null) {
                foreach ($tables as $t) {
                    if (stripos($t['table'], 'commun') !== false && $t['rows'] > 0) {
                        $this->stdout("\n");
                        $this->probeTable($probe, $t['table'], $limit, $patient);
                    }
                }
            }
            $this->stdout("\nДальше: --table=<схема.таблица> [--patient=…] [--limit=…] [--where=\"…\"] — поля и строки таблицы.\n");
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return $this->done(ExitCode::UNSPECIFIED_ERROR);
        }

        return $this->done(ExitCode::OK);
    }

    private function probeTable(\common\components\mis\MisDocProbe $probe, string $table, int $limit, ?string $patient): void
    {
        $this->stdout("== $table — поля\n");
        foreach ($probe->columns($table) as $c) {
            $this->stdout(sprintf("  %-40s %s%s%s\n", $c['column'], $c['type'], $c['len'] ? '(' . ($c['len'] < 0 ? 'max' : $c['len']) . ')' : '', $c['nullable'] ? '' : ' NOT NULL'));
        }
        $s = $probe->sample($table, $limit, $patient, $this->where !== null ? (string) $this->where : null);
        $this->stdout("== $table — последние строки (по {$s['order']}" . ($s['filter'] !== null ? ", {$s['filter']} = $patient" : ($patient !== null ? ', поля с пациентом нет — без отбора' : '')) . '): ' . count($s['rows']) . "\n");
        foreach ($s['rows'] as $i => $row) {
            $this->stdout('  --- ' . ($i + 1) . "\n");
            foreach ($row as $k => $v) {
                $this->stdout(sprintf("    %-36s %s\n", $k, \common\components\mis\MisDocProbe::describe($v)));
            }
        }
    }

    public function actionBranches(): int
    {
        foreach (Branch::find()->orderBy('id')->all() as $b) {
            $this->stdout(sprintf("%d %-24s %s%s | МИС: %s | приставка MOID: %s | импорт: %s%s\n", $b->id, $b->name, $b->is_main ? 'главная' : 'филиал', $b->active ? '' : ' (выключено)', $b->misTypeLabel, $b->moid_prefix ?: '—', $b->import_enabled ? 'вкл' : 'выкл', $b->hasMisSource() ? '' : ' (источник не настроен)'));
        }

        return ExitCode::OK;
    }

    public function actionImport(int $branchId): int
    {
        if ($this->limit !== null && (int) $this->limit < 1) {
            $this->stderr("--limit: целое число больше нуля.\n");

            return ExitCode::DATAERR;
        }
        try {
            $r = (new MisImportService())->run($branchId, (bool) $this->full, $this->limit === null ? null : (int) $this->limit, $this->budget === null ? null : (int) $this->budget, $this->batch === null ? null : max(1, (int) $this->batch));
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return $this->done(ExitCode::UNSPECIFIED_ERROR);
        }
        $this->stdout(sprintf("Итог: %s. Обработано %d (новых %d, обновлено %d, слито %d, без изменений %d), страниц %d, ошибок %d. Время %s с%s.\n",
            $r['status'], $r['processed'], $r['created'], $r['updated'], $r['merged'], $r['skipped'], $r['pages'], count($r['errors']),
            $r['seconds'] ?? 0, ($r['seconds'] ?? 0) > 0 ? sprintf(' (%.0f записей/с)', $r['processed'] / $r['seconds']) : ''));
        foreach (array_slice($r['errors'], 0, 20) as $e) {
            $this->stderr("  $e\n");
        }

        return $this->done($r['status'] === 'error' ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK);
    }

    /**
     * Связать с архивом (spec/MIS-ARCHIVE.md): один полный проход архивной МИС — карточки старой МИС привязываются к нашим пациентам с тем же MOID,
     * новых пациентов нет. Повторять можно: привяжутся пациенты, которых раньше у нас не было. Запускает и кнопка в backend → Подразделения.
     */
    public function actionArchive(int $branchId): int
    {
        $branch = Branch::findOne($branchId);
        if ($branch === null || $branch->archive_of === null) {
            $this->stderr("Подразделение $branchId не найдено или это не архивная МИС (поле «Прежняя МИС подразделения»).\n");

            return ExitCode::DATAERR;
        }
        try {
            $r = (new MisImportService())->run($branchId, true, null, 0);
        } catch (\Throwable $e) {
            $this->stderr('Ошибка: ' . $e->getMessage() . "\n");

            return $this->done(ExitCode::UNSPECIFIED_ERROR);
        }
        $this->stdout(sprintf("«%s»: %s. Прочитано %d, связано %d, нет у нас %d, ошибок %d. Время %s с.\n",
            $branch->name, $r['status'], $r['processed'], $r['updated'], $r['skipped'], count($r['errors']), $r['seconds'] ?? 0));
        foreach (array_slice($r['errors'], 0, 20) as $e) {
            $this->stderr("  $e\n");
        }

        return $this->done($r['status'] === 'error' ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK);
    }

    public function actionUsers(?int $branchId = null): int
    {
        $query = Branch::find()->where(['active' => 1])->andWhere(['<>', 'mis_type', 'none'])->orderBy('id');
        if ($branchId !== null) {
            $query->andWhere(['id' => $branchId]);
        }
        $failed = false;
        $found = false;
        foreach ($query->all() as $branch) {
            if (!$branch->hasMisSource()) {
                $this->stdout("{$branch->name}: источник МИС не настроен — пропуск.\n");
                continue;
            }
            $found = true;
            try {
                if ($this->dry) {
                    $source = (new MisImportService())->createSource($branch);
                    $users = MisUserSyncService::filter($source->fetchUsers(), MisUserSyncService::parseExclude((string) Yii::$app->settings->get('mis.users_exclude')));
                    $this->stdout(sprintf("%s: прочитано %d пользователей (без записи). Первые:\n", $branch->name, count($users)));
                    foreach (array_slice($users, 0, 10) as $u) {
                        $this->stdout(sprintf("  %-14s | логин %-20s | %s\n", $u->misId, $u->login ?? '—', $u->fullName));
                    }
                    continue;
                }
                $r = (new MisUserSyncService())->sync($branch);
                $this->stdout(sprintf("%s: пользователей %d (новых %d, изменено %d, выбыло %d, исключено %d); сопоставлено с учётками %d; администратор проставлен пациентам: %d.\n", $branch->name, $r['total'], $r['created'], $r['updated'], $r['deactivated'], $r['excluded'], $r['matched'], $r['admins']));
            } catch (\Throwable $e) {
                $failed = true;
                $this->stderr("{$branch->name}: ошибка: " . \common\components\mis\CharsetFix::scrub($e->getMessage()) . "\n");
            }
        }
        if (!$found && $branchId !== null) {
            $this->stderr("Подразделение $branchId не найдено, выключено или без МИС.\n");

            return ExitCode::DATAERR;
        }

        return $this->done($failed ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK);
    }

    /**
     * Служебные карточки главной клиники с числовым MOID меньше mis.import_min_moid (111, 7000…): импорт их больше не берёт, здесь — удалить
     * уже импортированные (решение Максима 2026-12-18). Персона только с такими карточками удаляется целиком (PatientRemoval: кабинет и портал,
     * файлы, все записи); есть другие карточки — удаляется только служебная карточка. Без --delete — только показать.
     */
    public function actionLowMoid(): int
    {
        $min = (int) Yii::$app->settings->get('mis.import_min_moid');
        if ($min <= 0) {
            $this->stdout("Порог mis.import_min_moid = 0: служебных карточек нет.\n");

            return ExitCode::OK;
        }
        $cards = (new \yii\db\Query())->from('{{%patient_mis_card}}')->where(['branch_id' => Branch::mainIds()])->andWhere(['REGEXP', 'moid', '^[0-9]+$'])->all();
        $cards = array_values(array_filter($cards, static fn ($c) => (int) $c['moid'] < $min));
        $byPerson = [];
        foreach ($cards as $c) {
            $byPerson[(int) $c['patient_id']][] = $c;
        }
        $this->stdout(sprintf("Карточек главной клиники с MOID меньше %d: %d, персон: %d.%s\n", $min, count($cards), count($byPerson), $this->delete ? '' : ' Только показ — удалить: --delete.'));
        $failed = 0;
        foreach ($byPerson as $pid => $list) {
            $patient = \common\models\Patient::findOne($pid);
            $others = (int) (new \yii\db\Query())->from('{{%patient_mis_card}}')->where(['patient_id' => $pid])->andWhere(['not in', 'id', array_column($list, 'id')])->count();
            $moids = implode(', ', array_column($list, 'moid'));
            $what = $others > 0 ? "есть другие карточки ($others) — удаляется только карточка" : 'персона целиком';
            $have = array_filter(\common\components\patient\PatientRemoval::summary($pid));
            $this->stdout(sprintf("  #%d %s — MOID %s; %s%s\n", $pid, $patient?->sort_name ?? '?', $moids, $what,
                $have !== [] ? '; есть: ' . implode(', ', array_map(static fn ($k, $v) => "$k $v", array_keys($have), $have)) : ''));
            if (!$this->delete) {
                continue;
            }
            try {
                if ($others > 0) {
                    Yii::$app->db->createCommand()->delete('{{%patient_mis_card_change}}', ['card_id' => array_column($list, 'id')])->execute();
                    Yii::$app->db->createCommand()->delete('{{%patient_mis_card}}', ['id' => array_column($list, 'id')])->execute();
                } elseif ($patient !== null) {
                    \common\components\patient\PatientRemoval::remove($patient, 'служебная карточка МИС (MOID меньше ' . $min . ')');
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->stderr("    не удалено: " . $e->getMessage() . "\n");
            }
        }
        if ($this->delete) {
            $this->stdout('Готово' . ($failed > 0 ? ", не удалось: $failed (повторите позже)" : '') . ".\n");
        }

        return $failed > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /**
     * Пересчитать первичную карточку всех персон (spec/MIS-ARCHIVE.md: связь из старой МИС тоже считается связью). Печатает персоны,
     * у которых сменился MOID, и те, где новый MOID уже у другой персоны (остаются как были). С --dry только показывает.
     */
    public function actionRefreshPersons(): int
    {
        $importer = new \common\components\mis\PatientImporter(new \common\components\mis\DbPatientRepository(Yii::$app->db), Branch::mainIds());
        $changed = $conflicts = 0;
        $ids = (new \yii\db\Query())->select('id')->from('{{%patient}}')->where(['merged_into_id' => null])->orderBy('id')->column();
        foreach ($ids as $id) {
            $tx = Yii::$app->db->beginTransaction();
            try {
                [$was, $now] = $importer->refresh((int) $id);
                $this->dry ? $tx->rollBack() : $tx->commit();
                if ($was !== $now) {
                    $changed++;
                    $this->stdout("  #$id: $was → $now\n");
                }
            } catch (\common\components\mis\PatientImportConflictException $e) {
                $tx->rollBack();
                $conflicts++;
                $this->stdout("  #$id: не изменён — " . $e->getMessage() . "\n");
            }
        }
        $this->stdout(sprintf("Персон: %d, сменился MOID: %d, не изменено из-за занятого MOID: %d.%s\n", count($ids), $changed, $conflicts, $this->dry ? ' Только показ (--dry).' : ''));

        return ExitCode::OK;
    }

    /**
     * MOID и связь карточек, сохранённые с ошибкой: русские буквы вместо латинских («ВК100535») и испорченная кодировка ARIA («ÂÊ100535»).
     * Карточка с исправленными MOID и связью проходит импорт заново (из сохранённых данных, без обращения к МИС): связь и объединение —
     * по обычным правилам (проверка личности, «Проблемные карточки МИС»). С --dry только показывает.
     */
    public function actionFixMoid(): int
    {
        $rows = (new \yii\db\Query())->from('{{%patient_mis_card}}')->where(['merged_into' => null])
            ->andWhere(['or', ['not regexp', 'moid', '^[A-Za-z0-9._-]*$'], ['not regexp', 'branch_moid', '^[A-Za-z0-9._-]*$']])->orderBy(['branch_id' => SORT_ASC, 'id' => SORT_ASC])->all();
        $fix = static fn ($v): ?string => $v === null ? null : \common\components\mis\CharsetFix::moid((string) $v, \common\components\mis\CharsetFix::NONE);
        $done = $failed = 0;
        foreach ($rows as $c) {
            [$moid, $link] = [$fix($c['moid']) ?? (string) $c['moid'], $fix($c['branch_moid'])];
            if ($moid === (string) $c['moid'] && $link === $c['branch_moid']) {
                continue;
            }
            $this->stdout(sprintf("  #%d (персона #%d, подразделение %d): MOID %s → %s, связь %s → %s\n", $c['id'], $c['patient_id'], $c['branch_id'], $c['moid'], $moid, $c['branch_moid'] ?? '—', $link ?? '—'));
            if ($this->dry) {
                $done++;
                continue;
            }
            $record = new \common\components\mis\PatientRecord([
                'branchId' => (int) $c['branch_id'], 'misPtId' => (string) $c['mis_pt_id'], 'misMoid' => $moid, 'branchMoid' => $link,
                'fullname' => (string) $c['fullname'], 'dob' => $c['dob'], 'sex' => $c['sex'], 'country' => $c['country'], 'city' => $c['city'], 'county' => $c['county'],
                'email' => $c['email'], 'providerRef' => $c['provider_ref'], 'alive' => (bool) $c['alive'], 'isTest' => (bool) $c['is_test'],
                'profit' => $c['profit'] === null ? null : (bool) $c['profit'], 'adminMisId' => $c['admin_staff_id'], 'operatorId' => $c['operator_id'],
                'createdAt' => $c['created_mis_at'] === null ? null : (int) $c['created_mis_at'], 'dlc' => (string) $c['dlc'],
            ]);
            $res = MisImportService::importerFor((int) $c['branch_id'], new \common\components\mis\DbPatientRepository(), false)->import([$record]);
            if ($res['errors'] !== []) {
                $failed++;
                $this->stderr('    ' . implode('; ', $res['errors']) . "\n");
            } else {
                $done++;
                if ($res['issues'] > 0) {
                    $this->stdout("    → «Проблемные карточки МИС» / объединение персон\n");
                }
            }
        }
        $this->stdout(sprintf("Исправлено: %d, ошибок: %d.%s\n", $done, $failed, $this->dry ? ' Только показ (--dry).' : ''));

        return $failed > 0 ? ExitCode::UNSPECIFIED_ERROR : ExitCode::OK;
    }

    /** Объединения карточек в МИС (spec/PATIENT-MERGE.md, 16): прочитать новые (подразделения с Doctor Eleks) и обработать — как воркер mis-import. */
    public function actionMerges(?int $branchId = null): int
    {
        if ($this->retry) { // «не удалось» — обработать заново (после исправления причины)
            $n = Yii::$app->db->createCommand()->update('{{%mis_card_merge}}', ['status' => \common\components\mis\MisCardMergeSync::NEW, 'operation_id' => null, 'error' => null, 'updated_at' => time()], ['status' => \common\components\mis\MisCardMergeSync::FAILED])->execute();
            $this->stdout("Заново: $n\n");
        }
        $query = Branch::find()->where(['active' => 1, 'archive_of' => null])->andWhere(['<>', 'mis_type', 'none'])->orderBy('id');
        if ($branchId !== null) {
            $query->andWhere(['id' => $branchId]);
        }
        foreach ($query->all() as $branch) {
            if ($branch->hasMisSource()) {
                $n = \common\components\mis\MisCardMergeSync::read($branch, (new MisImportService())->createSource($branch));
                $this->stdout("{$branch->name}: новых объединений из МИС: $n\n");
            }
        }
        foreach (\common\components\mis\MisCardMergeSync::process() as $status => $n) {
            $this->stdout("  $status: $n\n");
        }

        return $this->done(ExitCode::OK);
    }

    /** Исправляет в базе текст, испорченный кодировкой МИС (кириллица cp1251, прочитанная как Latin-1), в карточках и персонах. С --dry только показывает. */
    public function actionRepairText(): int
    {
        $db = Yii::$app->db;
        $total = 0;
        foreach ([['{{%patient_mis_card}}', ['fullname', 'country', 'county', 'city', 'email']], ['{{%patient}}', ['fullname', 'sort_name', 'country', 'county', 'city', 'email']]] as [$table, $cols]) {
            $cols = array_values(array_filter($cols, static fn ($c) => $db->getTableSchema($table)->getColumn($c) !== null));
            $where = ['or'];
            foreach ($cols as $c) {
                $where[] = ['regexp', $c, '[À-ÿ]{3}']; // быстрый отбор: подряд идущие символы À–ÿ
            }
            foreach ((new \yii\db\Query())->select(array_merge(['id'], $cols))->from($table)->where($where)->each(500) as $row) {
                $set = [];
                foreach ($cols as $c) {
                    $new = (string) $row[$c] === '' ? null : \common\components\mis\CharsetFix::repairRuns((string) $row[$c]);
                    if ($new !== null && $new !== $row[$c]) {
                        $set[$c] = $new;
                        $this->stdout(sprintf("%s #%d %s: %s  →  %s\n", trim($table, '{}%'), $row['id'], $c, $row[$c], $new));
                    }
                }
                if ($set !== []) {
                    $total++;
                    if (!$this->dry) {
                        $db->createCommand()->update($table, $set, ['id' => $row['id']])->execute();
                    }
                }
            }
        }
        $this->stdout(($this->dry ? "Будет исправлено записей: " : "Исправлено записей: ") . $total . "\n");

        return ExitCode::OK;
    }

    public function actionState(): int
    {
        foreach (Branch::find()->orderBy('id')->all() as $b) {
            $s = MisImportState::forBranch((int) $b->id);
            $this->stdout(sprintf("%d %-20s водяной знак: %s | запуск: %s | итог: %s | за последний запуск: %d | с начала (с повторами): %d | карточек в базе клиники: %d | в МИС: %s\n",
                $b->id, $b->name, $s->cursor_dlc ?? '—', $s->last_run_at ? date('Y-m-d H:i:s', (int) $s->last_run_at) : '—', $s->last_status ?? '—', (int) $s->last_processed, (int) $s->total_processed,
                \common\models\PatientMisCard::find()->where(['branch_id' => $b->id])->count(), $s->mis_total === null ? '—' : $s->mis_total . ' (' . date('Y-m-d H:i', (int) $s->mis_total_at) . ')'));
            if ($s->users_synced_at || $s->users_error) {
                $this->stdout(sprintf("     пользователи МИС: %s, записей %s%s\n", $s->users_synced_at ? date('Y-m-d H:i', (int) $s->users_synced_at) : 'не загружались', $s->users_count ?? '—', $s->users_error ? ' | ОШИБКА: ' . str_replace("\n", ' ', $s->users_error) : ''));
            }
            if ($s->last_error) {
                $this->stdout('     ' . str_replace("\n", "\n     ", $s->last_error) . "\n");
            }
        }

        return ExitCode::OK;
    }
}
