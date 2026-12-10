<?php

declare(strict_types=1);

namespace common\components\misdoc;

use common\components\document\DocumentException;
use common\components\document\DocumentSourceHandler;
use common\models\Branch;
use common\models\MisdocItem;
use common\models\MisdocLog;
use common\models\PatientDocument;
use Yii;

/**
 * Документы из МИС в документах пациента — расширение `document.source` → `mis` модуля «Документы из МИС» (spec/MIS-DOCS.md, раздел 10): файла на сервере клиники нет —
 * PDF собирается из МИС при открытии и публикации; заменить файл нельзя (правится в МИС); история — из МИС.
 */
final class MisSource implements DocumentSourceHandler
{
    public function content(PatientDocument $doc): array
    {
        [$branch, $item] = $this->resolve($doc);
        try {
            [$pdf, $name, $hash] = MisDocService::pdf($branch, $item);
        } catch (\Throwable $e) {
            Yii::warning('misdoc ' . $doc->source_ref . ': ' . $e->getMessage(), 'misdoc');
            throw new DocumentException(Yii::t('medadmin', 'МИС недоступна — документ сейчас открыть нельзя: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]));
        }
        if ($item->src_hash !== $hash && (bool) $doc->published) {
            $item->src_hash = $hash;
            $item->save(false);
        }

        return [$pdf, $name];
    }

    public function replaceDenied(PatientDocument $doc): ?string
    {
        return Yii::t('medadmin', 'Документ из МИС правится в МИС: заменить его файл нельзя.');
    }

    public function publishDenied(PatientDocument $doc): ?string
    {
        $item = $this->item($doc);
        if ($item === null) {
            return null;
        }
        if ($item->forbidden) {
            return Yii::t('medadmin', 'Документ закрыт в МИС — публиковать нельзя.');
        }
        if ($item->status !== 'APR' && !(bool) Yii::$app->settings->get('misdoc.manual_publish_unapproved')) {
            return Yii::t('medadmin', 'Документ не подтверждён в МИС — публиковать нельзя (настройка модуля «Документы из МИС»).');
        }

        return null;
    }

    public function afterDelete(PatientDocument $doc, int $userId): void
    {
        $item = $this->item($doc);
        if ($item === null || $userId <= 0 || $item->state !== MisdocItem::TAKEN) {
            return; // система (удалён/закрыт в МИС) — отмечает MisDocService::removeFromMis
        }
        $item->state = MisdocItem::REMOVED;
        $item->removed_at = time();
        $item->removed_by = $userId;
        $item->published_by = null;
        $item->save(false);
        MisdocLog::add((int) $item->branch_id, 'removed', $item->title . ' — удалён из карточки сотрудником: автоматически заново не берётся, вручную — можно', $item, $userId);
    }

    public function afterManualPublish(PatientDocument $doc, bool $published): void
    {
        $item = $this->item($doc);
        if ($item === null) {
            return;
        }
        $item->published_by = $published ? 'user' : null;
        $item->hidden_reason = $published ? null : 'staff';
        $item->hidden_info = null;
        $item->hidden_at = $published ? null : time();
        $item->save(false);
    }

    public function notifyChannels(PatientDocument $doc): array
    {
        $item = $this->item($doc);
        if ($item === null || $item->published_by !== 'auto') {
            return ['sms' => true, 'email' => true]; // опубликовал сотрудник — как у обычных документов
        }
        $s = Yii::$app->settings;

        return ['sms' => (bool) $s->get('misdoc.auto_notify_sms'), 'email' => (bool) $s->get('misdoc.auto_notify_email')];
    }

    public function notes(PatientDocument $doc): array
    {
        $item = $this->item($doc);
        if ($item === null) {
            return [];
        }
        $out = [];
        if ($item->hidden_reason === 'unapproved') {
            $out[] = Yii::t('medadmin', 'Скрыт: в МИС снято подтверждение') . ($item->hidden_info !== null ? ' (' . $item->hidden_info . ')' : '')
                . ((string) Yii::$app->settings->get('misdoc.reapprove') === 'send' ? '. ' . Yii::t('medadmin', 'Опубликуется снова после подтверждения и новой отправки на почту.') : '. ' . Yii::t('medadmin', 'Опубликуется снова после подтверждения.'));
        } elseif ($item->hidden_reason === 'no_cabinet' && !(bool) $doc->published) {
            $out[] = Yii::t('medadmin', 'Не опубликован автоматически: у пациента нет кабинета на портале.');
        } elseif ($item->hidden_reason === 'no_rule' && !(bool) $doc->published) {
            $info = (string) $item->hidden_info;
            [$kind, $rule] = array_pad(explode(':', $info, 2), 2, '');
            $out[] = match ($kind) {
                'hide' => Yii::t('medadmin', 'Не опубликован автоматически: правило публикации «{rule}» — не публиковать.', ['rule' => $rule]),
                'mis' => Yii::t('medadmin', 'Не опубликован автоматически: правило «{rule}» — «как в МИС», а в шаблоне МИС не отмечено «Відправляти при затвердженні».', ['rule' => $rule]),
                default => Yii::t('medadmin', 'Не опубликован автоматически: не подходит ни одно правило публикации (шаблон, статус или «отправлен на почту»).'),
            };
        } elseif ($item->status !== 'APR') {
            $out[] = Yii::t('medadmin', 'Не подтверждён в МИС.');
        }

        return $out;
    }

    public function history(PatientDocument $doc): array
    {
        [$branch, $item] = $this->resolve($doc);
        try {
            $rows = MisDocSources::for($branch)->history((int) $item->mis_doc_id);
        } catch (\Throwable $e) {
            throw new DocumentException(Yii::t('medadmin', 'МИС недоступна: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 300, '…')]));
        }
        $labels = [
            'created' => Yii::t('medadmin', 'создан'), 'edited' => Yii::t('medadmin', 'изменён'), 'approved' => Yii::t('medadmin', 'подтверждён'),
            'rejected' => Yii::t('medadmin', 'отклонён'), 'wassentbymail' => Yii::t('medadmin', 'отправлен на почту'), 'deleted' => Yii::t('medadmin', 'удалён'),
            'delete document' => Yii::t('medadmin', 'удалён'), 'printed' => Yii::t('medadmin', 'напечатан'),
        ];

        return array_map(static function (array $r) use ($labels) {
            $at = $r['at'] !== '' && ($t = strtotime($r['at'])) !== false ? date('d.m.Y H:i', $t) : $r['at'];

            return ['at' => $at, 'user' => $r['user'], 'action' => $labels[mb_strtolower($r['action'])] ?? $r['action']];
        }, $rows);
    }

    public function historyTitle(): string
    {
        return Yii::t('medadmin', 'МИС');
    }

    public function hasHistory(): bool
    {
        return true;
    }

    public function label(PatientDocument $doc): ?array
    {
        return [(int) $doc->created_by > 0 ? Yii::t('medadmin', 'из МИС (сотрудником)') : Yii::t('medadmin', 'из МИС (автоматически)'), (string) $doc->source_ref];
    }

    private function item(PatientDocument $doc): ?MisdocItem
    {
        // в веб-запросе карточка спрашивает у документа пометку, заметки, запреты — один запрос на документ; воркер читает заново
        if (!Yii::$app instanceof \yii\web\Application) {
            return MisdocItem::findOne(['document_id' => (int) $doc->id]);
        }
        $id = (int) $doc->id;
        if (!array_key_exists($id, self::$items)) {
            self::$items[$id] = MisdocItem::findOne(['document_id' => $id]);
        }

        return self::$items[$id];
    }

    /** @var array<int, MisdocItem|null> */
    private static array $items = [];

    public function prime(array $docs): void
    {
        if (!Yii::$app instanceof \yii\web\Application) {
            return;
        }
        $ids = array_values(array_diff(array_map(static fn (PatientDocument $d) => (int) $d->id, $docs), array_keys(self::$items)));
        if ($ids === []) {
            return;
        }
        foreach ($ids as $id) {
            self::$items[$id] = null;
        }
        foreach (MisdocItem::find()->where(['document_id' => $ids])->all() as $it) {
            self::$items[(int) $it->document_id] = $it;
        }
    }

    /** Учёт документа изменился (MisdocItem::afterSave) — перечитать. */
    public static function forget(): void
    {
        self::$items = [];
    }

    /** @return array{0: Branch, 1: MisdocItem} @throws DocumentException */
    private function resolve(PatientDocument $doc): array
    {
        $item = $this->item($doc);
        if ($item === null && preg_match('/^(\d+):(\d+)$/', (string) $doc->source_ref, $m) === 1) {
            $item = MisdocItem::findOne(['branch_id' => (int) $m[1], 'mis_doc_id' => (int) $m[2]]);
        }
        $branch = $item !== null ? Branch::findOne((int) $item->branch_id) : null;
        if ($item === null || $branch === null) {
            throw new DocumentException(Yii::t('medadmin', 'Документ МИС не найден в учёте модуля «Документы из МИС».'));
        }

        return [$branch, $item];
    }
}
