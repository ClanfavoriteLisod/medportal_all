<?php

declare(strict_types=1);

namespace common\components\document;

use common\models\PatientDocument;
use Yii;

/**
 * Документ источника, модуль которого выключен (или его обработчик пропал): файла на сервере клиники нет и собрать его не из чего —
 * открывается только облачная копия опубликованного; заменить и опубликовать нельзя, скрыть и удалить — можно
 * (модуль-источник сверит своё состояние, когда его включат).
 */
final class UnavailableSource implements DocumentSourceHandler
{
    public function __construct(private readonly string $moduleTitle)
    {
    }

    private function off(): string
    {
        return Yii::t('medadmin', 'Модуль «{module}» выключен', ['module' => $this->moduleTitle]);
    }

    public function content(PatientDocument $doc): array
    {
        throw new DocumentException($this->off() . ': ' . Yii::t('medadmin', 'файл документа сейчас недоступен (открывается только копия для пациента, если документ опубликован).'));
    }

    public function replaceDenied(PatientDocument $doc): ?string
    {
        return $this->off() . ': ' . Yii::t('medadmin', 'заменить файл документа нельзя.');
    }

    public function publishDenied(PatientDocument $doc): ?string
    {
        return $this->off() . ': ' . Yii::t('medadmin', 'опубликовать документ нельзя.');
    }

    public function afterDelete(PatientDocument $doc, int $userId): void
    {
    }

    public function prime(array $docs): void
    {
    }

    public function afterManualPublish(PatientDocument $doc, bool $published): void
    {
    }

    public function notifyChannels(PatientDocument $doc): array
    {
        return ['sms' => false, 'email' => false];
    }

    public function notes(PatientDocument $doc): array
    {
        return [$this->off() . ': ' . Yii::t('medadmin', 'документ открывается только из копии для пациента (если опубликован), заменить и опубликовать нельзя.')];
    }

    public function history(PatientDocument $doc): array
    {
        throw new DocumentException($this->off() . '.');
    }

    public function historyTitle(): string
    {
        return $this->moduleTitle;
    }

    public function label(PatientDocument $doc): ?array
    {
        return [$this->moduleTitle, $this->off()];
    }

    public function hasHistory(): bool
    {
        return false;
    }
}
