<?php

declare(strict_types=1);

namespace common\components\mis;

use Yii;
use yii\db\Connection;
use yii\db\Query;
use Medportal\Mis\PatientRecord;
use Medportal\Mis\CharsetFix;

/**
 * Хранилище проблемных карточек импорта МИС.
 *
 * Реестр хранит последний снимок исходной карточки по ключу (branch_id, mis_pt_id).
 * Он не выполняет merge и не меняет принадлежность patient_mis_card.
 */
final class PatientImportIssueStore
{
    public const TYPE_PATIENT_MERGE = 'patient_merge';
    public const TYPE_IDENTITY_CONFLICT = 'identity_conflict';
    public const TYPE_BRANCH_MOID_CONFLICT = 'branch_moid_conflict';
    public const TYPE_INVALID_PATIENT_DATA = 'invalid_patient_data';
    public const TYPE_MERGE_REJECTED = 'merge_rejected';

    public const STATUS_PENDING = 'pending';
    public const STATUS_MERGE_PENDING = 'merge_pending';
    public const STATUS_READY = 'ready';
    public const STATUS_MANUAL_REVIEW = 'manual_review';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_FAILED = 'failed';
    /** Сотрудник решил не импортировать карточку; изменится в МИС — снова обрабатывается (spec/PATIENT-MERGE.md, 13.1). */
    public const STATUS_SKIPPED = 'skipped';

    /** Решения сотрудника (колонка decision). */
    public const DECISION_LINK = 'link';
    public const DECISION_SEPARATE = 'separate';
    public const DECISION_SKIP = 'skip';
    public const DECISION_RETRY = 'retry';

    /** Фильтры страницы «Проблемные карточки МИС»: код => статусы. */
    public const FILTERS = [
        'review' => [self::STATUS_MANUAL_REVIEW, self::STATUS_FAILED],
        'waiting' => [self::STATUS_PENDING, self::STATUS_MERGE_PENDING, self::STATUS_READY, self::STATUS_PROCESSING],
        'skipped' => [self::STATUS_SKIPPED],
        'resolved' => [self::STATUS_RESOLVED],
    ];

    private Connection $db;

    public function __construct(?Connection $db = null)
    {
        $this->db = $db ?? Yii::$app->db;
    }

    /**
     * Сохранить или обновить проблемную карточку.
     *
     * Повторная доставка той же карточки обновляет payload существующей строки,
     * а не создаёт дубликат. При повторном возникновении проблемы после resolved
     * запись открывается заново.
     */
    public function record(
        PatientRecord $record,
        string $issueType,
        string $status = self::STATUS_PENDING,
        ?int $patientId = null,
        ?int $conflictingPatientId = null,
        ?string $operationId = null,
        ?string $errorMessage = null
    ): int {
        $this->assertIssueType($issueType);
        $this->assertStatus($status);

        if ((int) $record->branchId <= 0 || trim((string) $record->misPtId) === '') {
            throw new \InvalidArgumentException('Для проблемной карты обязательны branchId и misPtId.');
        }

        $now = time();
        $payload = json_encode(
            get_object_vars($record),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        $existing = (new Query())
            ->from('{{%patient_import_issue}}')
            ->where([
                'branch_id' => (int) $record->branchId,
                'mis_pt_id' => (string) $record->misPtId,
            ])
            ->one($this->db);

        $attributes = [
            'patient_id' => $patientId,
            'conflicting_patient_id' => $conflictingPatientId,
            'merge_operation_id' => $operationId,
            'issue_type' => $issueType,
            'status' => $status,
            'source_dlc' => (string) $record->dlc,
            'payload' => $payload,
            'error_message' => $errorMessage === null ? null : self::safeText($errorMessage),
            'updated_at' => $now,
            'resolved_at' => null,
        ];

        if ($existing !== false) {
            $this->db->createCommand()->update(
                '{{%patient_import_issue}}',
                $attributes,
                ['id' => (int) $existing['id']]
            )->execute();

            return (int) $existing['id'];
        }

        $this->db->createCommand()->insert('{{%patient_import_issue}}', $attributes + [
            'branch_id' => (int) $record->branchId,
            'mis_pt_id' => (string) $record->misPtId,
            'attempts' => 0,
            'created_at' => $now,
        ])->execute();

        return (int) $this->db->getLastInsertID();
    }

    /**
     * Сверить ожидающие проблемы с журналом операций merge.
     * Закрывает гонку, когда операция успела завершиться до фиксации issue-row в транзакции импорта.
     *
     * @return array{ready:int,manual_review:int}
     */
    public function reconcileOperationStates(): array
    {
        $operations = '{{%patient_merge_operation}}';
        $issues = '{{%patient_import_issue}}';

        $completed = (new Query())
            ->select('operation_id')
            ->from($operations)
            ->where(['status' => 'completed']);

        $ready = $this->db->createCommand()->update(
            $issues,
            [
                'status' => self::STATUS_READY,
                'error_message' => null,
                'updated_at' => time(),
            ],
            ['and', ['status' => self::STATUS_MERGE_PENDING], ['in', 'merge_operation_id', $completed]]
        )->execute();

        $rejected = (new Query())
            ->select('operation_id')
            ->from($operations)
            ->where(['status' => 'rejected']);

        $manual = $this->db->createCommand()->update(
            $issues,
            [
                'status' => self::STATUS_MANUAL_REVIEW,
                'issue_type' => self::TYPE_MERGE_REJECTED,
                'error_message' => 'Операция объединения отклонена; требуется ручная проверка.',
                'updated_at' => time(),
            ],
            ['and', ['status' => self::STATUS_MERGE_PENDING], ['in', 'merge_operation_id', $rejected]]
        )->execute();

        return ['ready' => $ready, 'manual_review' => $manual];
    }

    /**
     * Merge завершился: связанные карты можно безопасно повторно обработать.
     * Вызывается только после терминального COMPLETED, не после Portal ACK
     * до окончательной фиксации Clinic.
     */
    public function markOperationReady(string $operationId): int
    {
        return $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'status' => self::STATUS_READY,
                'error_message' => null,
                'updated_at' => time(),
            ],
            [
                'merge_operation_id' => $operationId,
                'status' => self::STATUS_MERGE_PENDING,
            ]
        )->execute();
    }

    /** Операция merge отклонена: карта остаётся на ручной проверке. */
    public function markOperationRejected(string $operationId, string $reason): int
    {
        return $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'status' => self::STATUS_MANUAL_REVIEW,
                'issue_type' => self::TYPE_MERGE_REJECTED,
                'error_message' => self::safeText($reason),
                'updated_at' => time(),
            ],
            [
                'merge_operation_id' => $operationId,
                'status' => self::STATUS_MERGE_PENDING,
            ]
        )->execute();
    }

    /**
     * Обновить снимок при повторном чтении изменившейся карты, не меняя состояние
     * и operation_id уже зарегистрированной проблемы.
     */
    public function refreshPayload(PatientRecord $record): bool
    {
        $payload = json_encode(
            get_object_vars($record),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );

        return $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'source_dlc' => (string) $record->dlc,
                'payload' => $payload,
                'updated_at' => time(),
            ],
            ['and',
                ['branch_id' => (int) $record->branchId],
                ['mis_pt_id' => (string) $record->misPtId],
                ['<>', 'status', self::STATUS_RESOLVED],
            ]
        )->execute() === 1;
    }

    /**
     * Записать решение сотрудника. $status — новый статус; $fromStatuses — допустимые текущие (иначе решение уже принято другим, false).
     */
    public function decide(int $id, string $decision, string $status, array $fromStatuses, ?int $userId, ?string $note): bool
    {
        $this->assertStatus($status);
        $now = time();
        $attrs = [
            'decision' => $decision,
            'decided_by' => $userId,
            'decided_at' => $now,
            'decision_note' => $note === null || trim($note) === '' ? null : mb_substr(trim($note), 0, 1000),
            'status' => $status,
            'updated_at' => $now,
        ];
        if ($status === self::STATUS_RESOLVED) {
            $attrs += ['error_message' => null, 'payload' => '{}', 'resolved_at' => $now];
        }
        if ($status === self::STATUS_READY) {
            $attrs += ['attempts' => 0, 'error_message' => null];
        }

        return $this->db->createCommand()->update('{{%patient_import_issue}}', $attrs, ['id' => $id, 'status' => $fromStatuses])->execute() === 1;
    }

    /**
     * У персоны изменились ФИО, дата рождения или пол в карточке МИС: проблемные карточки «на проверке», где она участвует, — на повтор
     * (данные исправили в МИС — объединение пройдёт без «Повторить»). Возвращает число карточек.
     */
    public function requeueForPatient(int $patientId): int
    {
        return $this->db->createCommand()->update('{{%patient_import_issue}}', ['status' => self::STATUS_READY, 'attempts' => 0, 'updated_at' => time()],
            ['and', ['status' => self::STATUS_MANUAL_REVIEW], ['or', ['patient_id' => $patientId], ['conflicting_patient_id' => $patientId]]])->execute();
    }

    /** Карточка, пропущенная сотрудником, изменилась в МИС и импортирована обычным путём — проблема закрыта. */
    public function closeSkipped(int $branchId, string $misPtId): void
    {
        $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            ['status' => self::STATUS_RESOLVED, 'payload' => '{}', 'resolved_at' => time(), 'updated_at' => time()],
            ['branch_id' => $branchId, 'mis_pt_id' => $misPtId, 'status' => self::STATUS_SKIPPED]
        )->execute();
    }

    /** @return array<string,int> сколько проблем в каждом фильтре FILTERS */
    public function counts(): array
    {
        $by = (new Query())->select(['n' => 'COUNT(*)', 'status'])->from('{{%patient_import_issue}}')->groupBy('status')->indexBy('status')->column($this->db);
        $out = [];
        foreach (self::FILTERS as $code => $statuses) {
            $out[$code] = 0;
            foreach ($statuses as $st) {
                $out[$code] += (int) ($by[$st] ?? 0);
            }
        }

        return $out;
    }

    /** Найти уже зарегистрированную проблему по стабильному ключу исходной карты. */
    public function findBySource(int $branchId, string $misPtId): ?array
    {
        $row = (new Query())
            ->from('{{%patient_import_issue}}')
            ->where(['branch_id' => $branchId, 'mis_pt_id' => $misPtId])
            ->one($this->db);

        return $row === false ? null : $row;
    }

    /** Получить сохранённый снимок для повторной обработки. */
    public function find(int $id): ?array
    {
        $row = (new Query())
            ->from('{{%patient_import_issue}}')
            ->where(['id' => $id])
            ->one($this->db);

        if ($row === false) {
            return null;
        }

        $payload = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new \UnexpectedValueException('Снимок проблемной карты имеет неверный формат.');
        }

        $row['record'] = new PatientRecord($payload);

        return $row;
    }

    /** Список проблем для административного интерфейса/диагностики. */
    public function findOpen(?int $branchId = null, int $limit = 100): array
    {
        $query = (new Query())
            ->from('{{%patient_import_issue}}')
            ->where(['not in', 'status', [self::STATUS_RESOLVED]])
            ->orderBy(['updated_at' => SORT_ASC, 'id' => SORT_ASC])
            ->limit(max(1, min(500, $limit)));

        if ($branchId !== null) {
            $query->andWhere(['branch_id' => $branchId]);
        }

        return $query->all($this->db);
    }

    /**
     * Восстановить записи, оставшиеся в processing после аварийного завершения воркера.
     * После исчерпания лимита попыток запись остаётся в реестре со статусом failed.
     */
    public function recoverStaleProcessing(int $ageSeconds = 900, int $maxAttempts = 5): int
    {
        $cutoff = time() - max(60, $ageSeconds);
        $failed = $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'status' => self::STATUS_FAILED,
                'error_message' => 'Воркер аварийно завершился; исчерпан лимит повторных попыток.',
                'updated_at' => time(),
            ],
            ['and', ['status' => self::STATUS_PROCESSING], ['<', 'updated_at', $cutoff], ['>=', 'attempts', max(1, $maxAttempts)]]
        )->execute();

        $ready = $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'status' => self::STATUS_READY,
                'error_message' => 'Повторная обработка возобновлена после сбоя воркера.',
                'updated_at' => time(),
            ],
            ['and', ['status' => self::STATUS_PROCESSING], ['<', 'updated_at', $cutoff], ['<', 'attempts', max(1, $maxAttempts)]]
        )->execute();

        return $failed + $ready;
    }

    /**
     * Атомарно забрать готовые записи для фоновой повторной обработки.
     * Конкурирующие воркеры могут прочитать один ID, но только один переведёт его в processing.
     *
     * @return int[] ID захваченных записей
     */
    public function claimReady(int $limit = 20): array
    {
        return $this->db->transaction(function () use ($limit): array {
            $ids = (new Query())
                ->select('id')
                ->from('{{%patient_import_issue}}')
                ->where(['status' => self::STATUS_READY])
                ->orderBy(['updated_at' => SORT_ASC, 'id' => SORT_ASC])
                ->limit(max(1, min(200, $limit)))
                ->column($this->db);

            $claimed = [];
            foreach ($ids as $id) {
                $id = (int) $id;
                $updated = $this->db->createCommand()->update(
                    '{{%patient_import_issue}}',
                    [
                        'status' => self::STATUS_PROCESSING,
                        'attempts' => new \yii\db\Expression('attempts + 1'),
                        'updated_at' => time(),
                    ],
                    ['id' => $id, 'status' => self::STATUS_READY]
                )->execute();

                if ($updated === 1) {
                    $claimed[] = $id;
                }
            }

            return $claimed;
        });
    }

    /** Вернуть зависшую/необработанную запись в очередь готовых после сбоя воркера. */
    public function releaseForRetry(int $id, ?string $errorMessage = null): bool
    {
        return $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'status' => self::STATUS_READY,
                'error_message' => $errorMessage === null ? null : self::safeText($errorMessage),
                'updated_at' => time(),
            ],
            ['id' => $id, 'status' => self::STATUS_PROCESSING]
        )->execute() === 1;
    }

    /** Завершить повторную обработку карты. */
    public function markResolved(int $id, string $expectedDlc): bool
    {
        return $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'status' => self::STATUS_RESOLVED,
                'error_message' => null,
                // После успешного replay исходный снимок больше не нужен; не храним лишние персональные данные.
                'payload' => '{}',
                'resolved_at' => time(),
                'updated_at' => time(),
            ],
            ['id' => $id, 'status' => self::STATUS_PROCESSING, 'source_dlc' => $expectedDlc]
        )->execute() === 1;
    }

    /** Зафиксировать ошибку повторной обработки, оставив карту доступной для повтора. */
    public function markFailed(int $id, string $errorMessage, string $expectedDlc): bool
    {
        return $this->db->createCommand()->update(
            '{{%patient_import_issue}}',
            [
                'status' => self::STATUS_FAILED,
                'error_message' => self::safeText($errorMessage),
                'updated_at' => time(),
            ],
            ['id' => $id, 'status' => self::STATUS_PROCESSING, 'source_dlc' => $expectedDlc]
        )->execute() === 1;
    }

    private function assertIssueType(string $type): void
    {
        if (!in_array($type, [
            self::TYPE_PATIENT_MERGE,
            self::TYPE_IDENTITY_CONFLICT,
            self::TYPE_BRANCH_MOID_CONFLICT,
            self::TYPE_INVALID_PATIENT_DATA,
            self::TYPE_MERGE_REJECTED,
        ], true)) {
            throw new \InvalidArgumentException('Неизвестный тип проблемы импорта: ' . $type);
        }
    }

    private function assertStatus(string $status): void
    {
        if (!in_array($status, [
            self::STATUS_PENDING,
            self::STATUS_MERGE_PENDING,
            self::STATUS_READY,
            self::STATUS_MANUAL_REVIEW,
            self::STATUS_PROCESSING,
            self::STATUS_RESOLVED,
            self::STATUS_FAILED,
            self::STATUS_SKIPPED,
        ], true)) {
            throw new \InvalidArgumentException('Неизвестный статус проблемной карты: ' . $status);
        }
    }

    private static function safeText(string $text): string
    {
        $text = CharsetFix::scrub($text);

        return mb_strlen($text) > 4000 ? mb_substr($text, 0, 3999) . '…' : $text;
    }
}
