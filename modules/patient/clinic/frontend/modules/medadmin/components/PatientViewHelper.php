<?php

namespace frontend\modules\medadmin\components;

use common\components\i18n\Tr;
use common\models\PatientDocument;
use common\models\User;
use Yii;
use yii\helpers\Html;

/**
 * Общие куски разметки карточки пациента (views/patient): кнопка «історія» с модальным окном, окно с формой,
 * формы загрузки и прикрепления документов. Раньше это были замыкания в начале view.php; один экземпляр создаётся
 * в view.php и передаётся в части карточки как `$ui`.
 */
class PatientViewHelper
{
    /** @var array<string,string> study_iuid => подпись исследования («тип · дата») для текстов событий и ссылок */
    private array $studyLabels;

    /** @var array<int,User|null> кэш пользователей для журнала истории */
    private array $evUsers = [];

    /**
     * Помощник для одной карточки: запоминает подписи исследований, по которым в текстах событий UID заменяется «типом · датой».
     *
     * @param array<string,string> $studyLabels подписи исследований по study_iuid
     */
    public function __construct(array $studyLabels = [])
    {
        $this->studyLabels = $studyLabels;
    }

    /** В тексте события заменяет UID исследования подписью «тип · дата» (или словом «дослідження»). */
    public function evText(string $text): string
    {
        $labels = $this->studyLabels;
        $text = Tr::out($text); // текст события хранится по-русски
        return (string) preg_replace_callback('/\b\d+(?:\.\d+){4,}\b/', static function (array $m) use ($labels): string {
            return isset($labels[$m[0]]) ? '«' . $labels[$m[0]] . '»' : Yii::t('medadmin', 'исследование');
        }, $text);
    }

    /** Кнопка «історія (N)» и модальное окно <dialog> с таблицей «Час / Хто / Розділ / Подія»; `$summary` — готовый HTML с текущим станом над таблицей. Пустой список — пустая строка. */
    public function historyBtn(string $id, string $title, array $evs, string $summary = ''): string
    {
        if ($evs === []) {
            return '';
        }
        $section = static function (string $action): string {
            if (strpos($action, 'archive') === 0) { return Yii::t('medadmin', 'Архив'); }
            if (preg_match('/^(approve|hide|hidden|pending|decision|unpublish|publish)/', $action)) { return Yii::t('medadmin', 'Для пациента'); }
            if (preg_match('/(doc|attach|detach)/', $action)) { return Yii::t('medadmin', 'Документы'); }
            return '';
        };
        $rows = '';
        foreach ($evs as $ev) {
            $uid = $ev->user_id ? (int) $ev->user_id : 0;
            if ($uid && !array_key_exists($uid, $this->evUsers)) {
                $this->evUsers[$uid] = User::find()->with('profile')->where(['id' => $uid])->one();
            }
            $who = $uid ? ($this->evUsers[$uid] !== null ? $this->evUsers[$uid]->displayName : '#' . $uid) : Yii::t('medadmin', 'система / пациент');
            $sec = $id === 'hist-all' ? \common\components\patient\EventText::section((string) $ev->entity) : ($section((string) $ev->action) ?: (strpos($id, 'hist-doc-') === 0 ? Yii::t('medadmin', 'Документы') : ''));
            $rows .= '<tr><td class="text-nowrap">' . Html::encode(date('d.m.Y H:i', (int) $ev->created_at)) . '</td><td>' . Html::encode($who) . '</td><td>'
                . ($sec !== '' ? '<span class="badge text-bg-light border fw-normal">' . Html::encode($sec) . '</span>' : '') . '</td><td>' . Html::encode($this->evText((string) $ev->detail)) . '</td></tr>';
        }
        return '<button type="button" class="btn btn-sm btn-outline-secondary" data-pv-dialog="' . Html::encode($id) . '">' . Html::encode(Yii::t('medadmin', 'история ({count})', ['count' => count($evs)])) . '</button>'
            . '<dialog class="pv-dialog" id="' . Html::encode($id) . '"><div class="pv-dialog-head"><h3 class="h6 mb-0">' . Html::encode($title) . '</h3>'
            . '<button type="button" class="btn-close" data-pv-close aria-label="' . Html::encode(Yii::t('medadmin', 'Закрыть')) . '"></button></div>'
            . ($summary !== '' ? '<div class="pv-dialog-sum">' . $summary . '</div>' : '')
            . '<div class="pv-dialog-body"><table class="table table-sm align-middle"><thead><tr><th>' . Html::encode(Yii::t('medadmin', 'Время')) . '</th><th>' . Html::encode(Yii::t('medadmin', 'Кто')) . '</th><th>' . Html::encode(Yii::t('medadmin', 'Раздел')) . '</th><th>' . Html::encode(Yii::t('medadmin', 'Событие')) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></dialog>';
    }

    /** Кнопка и модальное окно с формой; `$body` — готовый HTML формы, `$hint` — HTML-подсказка над ней. */
    public function formDialog(string $id, string $btnLabel, string $title, string $body, string $btnClass = 'btn-outline-primary', string $hint = ''): string
    {
        return '<button type="button" class="btn btn-sm ' . $btnClass . '" data-pv-dialog="' . Html::encode($id) . '">' . Html::encode($btnLabel) . '</button>'
            . '<dialog class="pv-dialog pv-dialog-sm" id="' . Html::encode($id) . '"><div class="pv-dialog-head"><h3 class="h6 mb-0">' . Html::encode($title) . '</h3>'
            . '<button type="button" class="btn-close" data-pv-close aria-label="' . Html::encode(Yii::t('medadmin', 'Закрыть')) . '"></button></div>'
            . ($hint !== '' ? '<div class="pv-dialog-sum">' . $hint . '</div>' : '')
            . '<div class="pv-dialog-form">' . $body . '</div></dialog>';
    }

    /** @var array<int, \common\models\Patient|null> */
    private array $patients = [];

    /** Форма загрузки документов; `$iuid` задан — файлы сразу прикрепляются к этому исследованию. */
    public function uploadForm(int $patientId, string $iuid, string $defType, string $defDate): string
    {
        $accept = '.pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png';
        $patient = $this->patients[$patientId] ??= \common\models\Patient::findOne($patientId); // форма — у каждого исследования
        $gate = $patient !== null && class_exists(\common\components\cabinet\CabinetAuto::class) ? \common\components\cabinet\CabinetAuto::formAttrs(Yii::$app->view, $patient, true) : [];

        return Html::beginForm(['document/upload', 'patientId' => $patientId], 'post', ['enctype' => 'multipart/form-data'] + $gate)
            . ($iuid !== '' ? Html::hiddenInput('iuid', $iuid) : '')
            . '<div class="mb-2"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Тип')) . '</label>' . Html::dropDownList('doc_type', $defType, PatientDocument::typeLabels(), ['class' => 'form-select form-select-sm']) . '</div>'
            . '<div class="mb-2"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Дата документа')) . '</label>' . Html::input('date', 'doc_date', $defDate, ['class' => 'form-control form-control-sm', 'required' => true]) . '</div>'
            . '<div class="mb-2"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Комментарий')) . '</label>' . Html::textInput('comment', '', ['class' => 'form-control form-control-sm', 'maxlength' => 500]) . '</div>'
            . '<div class="mb-2"><label class="form-label small mb-0">' . Html::encode(Yii::t('medadmin', 'Файлы (можно несколько; PDF, JPG, PNG, до {mb} МБ каждый)', ['mb' => (int) Yii::$app->settings->get('document.max_size_mb')])) . '</label>'
            . Html::fileInput('file[]', null, ['multiple' => true, 'class' => 'form-control form-control-sm', 'accept' => $accept, 'required' => true]) . '</div>'
            . '<label class="form-check small mb-1"><input type="checkbox" class="form-check-input" name="merge" value="1"> <span class="form-check-label">' . Html::encode(Yii::t('medadmin', 'объединить фото (JPG, PNG) в один PDF')) . ' <span class="text-muted">— ' . Html::encode(Yii::t('medadmin', 'по странице на фото, в порядке выбора; PDF-файлы загружаются отдельно')) . '</span></span></label>'
            . '<label class="form-check small mb-3"><input type="hidden" name="publish" value="0">'
            . Html::checkbox('publish', (bool) Yii::$app->settings->get('document.publish_on_upload'), ['class' => 'form-check-input', 'value' => 1, 'uncheck' => null]) . ' <span class="form-check-label">' . Html::encode(Yii::t('medadmin', 'показать пациенту')) . '</span></label>'
            . '<div class="text-end">' . Html::submitButton($iuid !== '' ? Yii::t('medadmin', 'Загрузить и прикрепить') : Yii::t('medadmin', 'Загрузить'), ['class' => 'btn btn-primary btn-sm']) . '</div>'
            . Html::endForm();
    }

    /** Форма «прикрепить»: документ к исследованию (выбор из документов) или исследование к документу (выбор из исследований). */
    public function attachForm(int $patientId, array $options, string $hiddenName, string $hiddenValue, string $pickName, string $empty): string
    {
        if ($options === []) {
            return '<div class="text-muted small">' . Html::encode($empty) . '</div>';
        }
        $items = '';
        foreach ($options as $val => $text) {
            $items .= '<label class="pv-pick"><input type="radio" class="form-check-input" name="' . Html::encode($pickName) . '" value="' . Html::encode((string) $val) . '" required> <span>' . Html::encode($text) . '</span></label>';
        }
        return Html::beginForm(['document/attach', 'patientId' => $patientId], 'post') . Html::hiddenInput($hiddenName, $hiddenValue) . ($hiddenName === 'iuid' ? Html::hiddenInput('ret', 'study') : '')
            . '<div class="pv-picklist mb-3">' . $items . '</div><div class="text-end">' . Html::submitButton(Yii::t('medadmin', 'Прикрепить'), ['class' => 'btn btn-primary btn-sm']) . '</div>' . Html::endForm();
    }
}
