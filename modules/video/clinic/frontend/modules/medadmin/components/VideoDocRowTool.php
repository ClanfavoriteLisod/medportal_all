<?php

declare(strict_types=1);

namespace frontend\modules\medadmin\components;

use common\components\document\DocumentRowTool;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\VideoRecord;
use frontend\modules\medadmin\Module;
use Yii;
use yii\helpers\Html;
use yii\web\View;

/**
 * «К видео» в строке документа (расширение `document.row-tool` модуля «Видео процедур»): выбрать видео пациента, к которому прикрепить документ.
 * Только при праве на действие (video/doc-attach → video.add); видео и связи читаются один раз на карточку.
 */
final class VideoDocRowTool implements DocumentRowTool
{
    /** @var array<int, array{0: VideoRecord[], 1: array<int, int[]>}> пациент => [видео, документ => [видео]] */
    private static array $cache = [];

    public function render(View $view, PatientDocument $doc, Patient $patient, object $ui): string
    {
        if (!Module::can('video/doc-to')) {
            return '';
        }
        [$videos, $links] = self::$cache[(int) $patient->id] ??= self::load((int) $patient->id);
        $linked = $links[(int) $doc->id] ?? [];
        $fmt = Yii::$app->formatter;
        $label = static fn (VideoRecord $r): string => trim($r->title . ($r->recorded_at ? ' · ' . $fmt->asDatetime((int) $r->recorded_at, 'php:d.m.Y H:i') : '')) . ' — ' . $r->statusLabel();
        $items = '';
        foreach ($videos as $r) {
            if (!in_array((int) $r->id, $linked, true)) {
                $items .= '<label class="pv-pick"><input type="radio" class="form-check-input" name="video" value="' . (int) $r->id . '" required> <span>' . Html::encode($label($r)) . '</span></label>';
            }
        }
        $body = $items === ''
            ? '<div class="text-muted small">' . Html::encode($videos === [] ? Yii::t('medadmin', 'У пациента нет видео.') : Yii::t('medadmin', 'Документ уже прикреплён ко всем видео пациента.')) . '</div>'
            : Html::beginForm(['video/doc-to'], 'post') . Html::hiddenInput('doc', (int) $doc->id)
                . '<div class="pv-picklist mb-3">' . $items . '</div><div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Прикрепить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm();
        $already = array_values(array_filter($videos, static fn (VideoRecord $r) => in_array((int) $r->id, $linked, true)));
        $hint = Yii::t('medadmin', 'Документ: {name}', ['name' => '<strong>' . Html::encode($doc->typeLabel . ' ' . $doc->doc_date) . '</strong> — ' . Html::encode($doc->filename)])
            . ($already !== [] ? '<br>' . Html::encode(Yii::t('medadmin', 'Уже прикреплён к видео: {list}', ['list' => implode('; ', array_map(static fn (VideoRecord $r) => $r->title, $already))])) : '');

        return $ui->formDialog('dlg-vid-' . (int) $doc->id, Yii::t('medadmin', 'К видео'), Yii::t('medadmin', 'Прикрепить документ к видео'), $body, 'btn-outline-primary', $hint);
    }

    /** @return array{0: VideoRecord[], 1: array<int, int[]>} */
    private static function load(int $patientId): array
    {
        $videos = VideoRecord::alive()->andWhere(['patient_id' => $patientId])
            ->orderBy(['recorded_at' => SORT_DESC, 'id' => SORT_DESC])->all();
        $links = [];
        if ($videos !== []) {
            foreach ((new \yii\db\Query())->select(['video_id', 'document_id'])->from('{{%video_document}}')->where(['video_id' => array_map(static fn ($r) => (int) $r->id, $videos)])->all() as $row) {
                $links[(int) $row['document_id']][] = (int) $row['video_id'];
            }
        }

        return [$videos, $links];
    }
}
