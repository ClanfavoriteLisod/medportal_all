<?php

namespace backend\controllers;

use common\components\handout\HandoutPage;
use common\components\handout\tpl\Tpl;
use common\components\handout\tpl\TplRenderer;
use common\components\handout\tpl\TplSource;
use Yii;
use yii\helpers\Html;
use yii\web\BadRequestHttpException;
use yii\web\MethodNotAllowedHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;
use yii\web\UploadedFile;

/**
 * Конструктор документов пациенту (модуль «Печать и отправка»): документы из блоков (буклеты, инструкция…), типы блоков (их шаблоны — код), общее оформление,
 * версии, перенос файлом, картинки, справка. Хранилище — Tpl. Доступ — manageSystem (SecuredController).
 */
class HandoutDocController extends SecuredController
{
    /** Список: документы конструктора, типы блоков, оформление. */
    public function actionIndex()
    {
        return $this->render('index', ['sources' => Tpl::sources(), 'types' => Tpl::types(), 'ready' => Tpl::ready()]);
    }

    // ---- документ ----

    public function actionEdit(string $code, string $lang = 'uk')
    {
        $src = $this->source($code);
        $this->lang($lang);
        $types = [];
        foreach (Tpl::types() as $c => $t) {
            if ($t['system'] !== 'frame') {
                $types[$c] = ['title' => $t['title'], 'description' => $t['description'], 'container' => $t['container'], 'system' => $t['system'], 'fields' => $t['fields']];
            }
        }

        $doc = Tpl::document($code) ?? throw new NotFoundHttpException('Нет такого варианта документа.');

        return $this->render('edit', [
            'code' => $code, 'src' => $src, 'lang' => $lang, 'doc' => $doc, 'types' => $types, 'variants' => Tpl::variants(Tpl::base($code)), 'usage' => Tpl::usage($code),
            'versions' => Tpl::versions('document', $code), 'assets' => Tpl::assets(),
        ]);
    }

    /** Предпросмотр несохранённого документа: target print | mail | text. */
    public function actionPreview()
    {
        $this->post();
        $r = Yii::$app->request;
        $src = $this->source((string) $r->post('code'));
        $doc = Tpl::normDoc((array) json_decode((string) $r->post('doc'), true));

        return $this->asJson(self::preview($src, $doc, $this->lang((string) $r->post('lang')), (string) $r->post('target', 'print'),
            (array) json_decode((string) $r->post('flags', '{}'), true), $r->post('hidden') === '1', true));
    }

    public function actionSave()
    {
        $this->post();
        $r = Yii::$app->request;
        $code = (string) $r->post('code');
        $src = $this->source($code);
        $doc = json_decode((string) $r->post('doc'), true);
        if (!is_array($doc)) {
            throw new BadRequestHttpException('Документ не прочитан.');
        }
        Tpl::saveDocument($code, $doc, trim((string) $r->post('note')));
        $check = self::preview($src, Tpl::normDoc($doc), 'uk', 'print', [], false, false)['warnings'];

        return $this->asJson(['ok' => true, 'message' => 'Сохранено: ' . $src->title() . '.', 'warnings' => $check]);
    }

    /** Новый вариант документа — копия этого (название — своё). Выбрать его — настройкой модуля, которому нужен документ. */
    public function actionVariant(string $code)
    {
        $this->post();
        $this->source($code);
        $new = Tpl::createVariant($code, (string) Yii::$app->request->post('title'));
        Yii::$app->session->setFlash('success', 'Создан вариант «' . Tpl::variants(Tpl::base($code))[$new] . '». Чтобы его использовать, выберите его в настройке модуля: ' . $this->settingsHint($code) . '.');

        return $this->redirect(['edit', 'code' => $new]);
    }

    public function actionRename(string $code)
    {
        $this->post();
        $this->source($code);
        $doc = Tpl::document($code) ?? throw new NotFoundHttpException();
        unset($doc['customized'], $doc['variant']);
        $doc['title'] = trim((string) Yii::$app->request->post('title'));
        Tpl::saveDocument($code, $doc, 'переименован');

        return $this->redirect(['edit', 'code' => $code]);
    }

    /** Основной — вернуть по умолчанию; вариант — удалить (если ни один модуль его не использует). */
    public function actionReset(string $code)
    {
        $this->post();
        $src = $this->source($code);
        if ($code !== Tpl::base($code)) {
            if (($used = Tpl::usage($code)) !== []) {
                Yii::$app->session->setFlash('danger', 'Вариант используется: ' . implode(', ', $used) . '. Сначала выберите там другой.');

                return $this->redirect(['edit', 'code' => $code]);
            }
            $title = Tpl::variants(Tpl::base($code))[$code] ?? $code;
            Tpl::resetDocument($code);
            Yii::$app->session->setFlash('success', 'Вариант «' . $title . '» удалён (его содержимое — в истории версий).');

            return $this->redirect(['index']);
        }
        Tpl::resetDocument($code);
        Yii::$app->session->setFlash('success', 'Возвращён документ по умолчанию: ' . $src->title() . '. Прежний — в версиях.');

        return $this->redirect(['edit', 'code' => $code]);
    }

    /** Вернуть версию (она сохраняется как новая). */
    public function actionRestore(string $code, int $id)
    {
        $this->post();
        $src = $this->source($code);
        $body = Tpl::version($id, 'document', $code);
        if ($body === null) {
            Tpl::resetDocument($code);
        } else {
            Tpl::saveDocument($code, $body, 'возвращена версия №' . $id);
        }
        Yii::$app->session->setFlash('success', 'Возвращена версия №' . $id . ': ' . $src->title() . '.');

        return $this->redirect(['edit', 'code' => $code]);
    }

    /** Документ файлом: сам документ, изменённые и свои типы блоков, которые в нём есть, картинки. */
    public function actionExport(string $code)
    {
        $src = $this->source($code);
        $doc = Tpl::document($code);
        unset($doc['customized']);
        $used = [];
        $assets = [];
        $walk = static function (array $blocks) use (&$walk, &$used, &$assets): void {
            foreach ($blocks as $b) {
                $t = Tpl::type($b['type']);
                if ($t !== null && $t['customized']) {
                    $used[$b['type']] = array_diff_key($t, array_flip(['code', 'builtin', 'customized']));
                }
                foreach ($t['fields'] ?? [] as $f) {
                    if ($f['type'] === 'image' && is_numeric($b['set'][$f['key']] ?? null) && ($a = Tpl::asset((int) $b['set'][$f['key']])) !== null) {
                        $assets[(int) $b['set'][$f['key']]] = ['name' => $a['name'], 'mime' => $a['mime'], 'data' => base64_encode($a['data'])];
                    }
                }
                $walk($b['children']);
            }
        };
        $walk($doc['blocks']);
        $json = json_encode(['format' => 'handout-document', 'version' => 1, 'code' => $code, 'title' => $src->title(), 'exported' => date('c'),
            'document' => $doc, 'blockTypes' => $used, 'assets' => $assets], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        return Yii::$app->response->sendContentAsFile($json, $code . '-' . date('Ymd-Hi') . '.json', ['mimeType' => 'application/json']);
    }

    /** Загрузить документ из файла (выгруженного здесь или на другом сервере): типы блоков из файла заменяют здешние, картинки добавляются. */
    public function actionImport(string $code)
    {
        $this->post();
        $src = $this->source($code);
        $file = UploadedFile::getInstanceByName('file');
        $data = $file !== null ? json_decode((string) file_get_contents($file->tempName), true) : null;
        if (!is_array($data) || ($data['format'] ?? '') !== 'handout-document' || !is_array($data['document'] ?? null)) {
            Yii::$app->session->setFlash('danger', 'Это не файл документа конструктора.');

            return $this->redirect(['edit', 'code' => $code]);
        }
        $map = [];
        foreach ((array) ($data['assets'] ?? []) as $old => $a) {
            $bin = base64_decode((string) ($a['data'] ?? ''), true);
            if ($bin !== false && in_array($a['mime'] ?? '', ['image/png', 'image/jpeg', 'image/gif'], true)) {
                $map[(string) $old] = Tpl::addAsset((string) ($a['name'] ?? 'image'), (string) $a['mime'], $bin);
            }
        }
        foreach ((array) ($data['blockTypes'] ?? []) as $c => $t) {
            if (is_array($t) && preg_match('/^[a-z][a-z0-9-]{1,39}$/', (string) $c) === 1) {
                Tpl::saveType((string) $c, $t, 'из файла документа «' . $src->title() . '»');
            }
        }
        $remap = static function (array $blocks) use (&$remap, $map): array {
            foreach ($blocks as &$b) {
                foreach (Tpl::type((string) ($b['type'] ?? ''))['fields'] ?? [] as $f) {
                    if ($f['type'] === 'image' && isset($b['set'][$f['key']], $map[(string) $b['set'][$f['key']]])) {
                        $b['set'][$f['key']] = $map[(string) $b['set'][$f['key']]];
                    }
                }
                $b['children'] = $remap((array) ($b['children'] ?? []));
            }

            return $blocks;
        };
        $doc = $data['document'];
        $doc['blocks'] = $remap((array) ($doc['blocks'] ?? []));
        Tpl::saveDocument($code, $doc, 'загружен из файла' . (($data['code'] ?? $code) !== $code ? ' (документ «' . $data['code'] . '»)' : ''));
        Yii::$app->session->setFlash('success', 'Документ загружен из файла' . ($data['blockTypes'] ?? [] ? '; типы блоков: ' . implode(', ', array_keys($data['blockTypes'])) : '') . '. Прежний — в версиях.');

        return $this->redirect(['edit', 'code' => $code]);
    }

    // ---- картинки ----

    public function actionAssetUpload()
    {
        $this->post();
        $file = UploadedFile::getInstanceByName('file');
        if ($file === null || $file->error !== UPLOAD_ERR_OK || $file->size > 2 * 1024 * 1024) {
            return $this->asJson(['ok' => false, 'message' => 'Картинка не загружена (не больше 2 МБ).']);
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($file->tempName);
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/gif'], true)) {
            return $this->asJson(['ok' => false, 'message' => 'Нужна картинка PNG, JPEG или GIF (WebP и SVG почта и PDF не показывают).']);
        }
        $id = Tpl::addAsset($file->name, $mime, (string) file_get_contents($file->tempName));

        return $this->asJson(['ok' => true, 'id' => $id, 'name' => $file->name]);
    }

    public function actionAsset(int $id)
    {
        $a = Tpl::asset($id) ?? throw new NotFoundHttpException();
        $resp = Yii::$app->response;
        $resp->format = Response::FORMAT_RAW;
        $resp->headers->set('Content-Type', $a['mime']);
        $resp->headers->set('Cache-Control', 'private, max-age=86400');

        return $a['data'];
    }

    // ---- справка ----

    public function actionHelp()
    {
        return $this->render('help', ['types' => Tpl::types(), 'sources' => Tpl::sources()]);
    }

    // ---- общее ----

    /**
     * Предпросмотр документа: print — листы (HandoutPage::draft), mail — письмо, text — текст письма.
     *
     * @param array<string,bool> $flags условия (не заданные — как в примере)
     * @return array{html:string,info:string,warnings:list<string>}
     */
    public static function preview(TplSource $src, array $doc, string $lang, string $target, array $flags, bool $hidden, bool $trace, ?array $theme = null): array
    {
        $data = $src->sample();
        foreach ($src->flags() as $f => $unused) {
            if (array_key_exists($f, $flags)) {
                $data['flags'][$f] = (bool) $flags[$f];
            }
        }
        foreach ($data['flags'] as $f => $on) {
            if (!$on && isset($data['vars'][$f])) {
                $data['vars'][$f] = ''; // условие выключено — и данных нет (пароль не выдан и т. п.)
            }
        }
        $opt = ['showHidden' => $hidden, 'trace' => $trace] + ($theme !== null ? ['theme' => $theme] : []);
        $r = new TplRenderer($doc, $lang, $data, $opt);
        $code = Tpl::CODES[$lang];
        switch ($target) {
            case 'mail':
                $html = $r->mail();
                $info = 'Тема: ' . $r->subject();
                break;
            case 'web':
                $w = $r->web();
                $html = '<!doctype html><html><head><meta charset="utf-8"><style>body{font:15px/1.5 system-ui,-apple-system,"Segoe UI",Arial,sans-serif;color:#1b2a26;margin:0;background:#f4f6f5}'
                    . '.pg{max-width:860px;margin:16px auto;background:#fff;border-radius:12px;padding:20px 24px}.pg>h2{font-size:1.4rem;margin:0 0 12px}</style><style>' . $w['css'] . '</style></head><body><div class="pg"><h2>'
                    . Html::encode($r->subject()) . '</h2>' . $w['html'] . '</div></body></html>';
                $info = 'страница портала (блоки по модулям — как сейчас в клинике; портал решает их сам)';
                break;
            case 'text':
                $html = '<!doctype html><meta charset="utf-8"><pre style="white-space:pre-wrap;font:13px/1.5 monospace;margin:16px">' . Html::encode($r->text()) . '</pre>';
                $info = 'Текст письма (для почтовых программ без HTML) · тема: ' . $r->subject();
                break;
            default:
                $p = $r->print();
                $html = HandoutPage::draft($p['pages'], $p['foot'], $p['css'], $code, false);
                $info = 'листов: ' . count($p['pages']) . ' · тема и имя файла: ' . $r->subject();
        }

        return ['html' => $html, 'info' => $info, 'warnings' => $r->warnings()];
    }

    /** Где выбирается вариант этого документа: названия настроек модулей. */
    private function settingsHint(string $code): string
    {
        $out = [];
        foreach (Yii::$app->settings->definitions() as $def) {
            if (($def['options_from'] ?? '') === Tpl::class . '::variantOptions' && ($def['options_arg'] ?? '') === Tpl::base($code)) {
                $out[] = '«' . $def['label'] . '» (модуль «' . (\common\modules\ModuleRegistry::get((string) ($def['module'] ?? ''))?->title() ?? '') . '»)';
            }
        }

        return $out !== [] ? implode(', ', $out) : 'ни один модуль пока не выбирает вариант этого документа';
    }

    private function source(string $code): TplSource
    {
        return Tpl::source($code) ?? throw new NotFoundHttpException('Нет такого документа (или его модуль выключен).');
    }

    private function lang(string $lang): string
    {
        if (!isset(Tpl::LANGS[$lang])) {
            throw new BadRequestHttpException('Нет такого языка.');
        }

        return $lang;
    }

    private function post(): void
    {
        if (!Yii::$app->request->isPost) {
            throw new MethodNotAllowedHttpException('Только POST.');
        }
    }
}
