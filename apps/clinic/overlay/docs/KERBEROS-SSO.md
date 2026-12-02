# Прозрачный вход (Kerberos SSO): настройка и диагностика

Сотрудник открывает `https://<хост>/medadmin` в браузере, вошедшем в домен, и попадает в кабинет без пароля.
Работает через Apache `mod_auth_gssapi` на адресах `/site/sso` и `/admin/site/sso`. Включается в Backend → Модули → AD / LDAP («Вход без пароля», «сразу, без кнопки»); Apache и keytab — как ниже. Общая часть описана в `docs/sso.md` ядра;
здесь — то, что нужно знать для медпортала.

Для Angular-приложений (SPA через API) вход без пароля настраивается отдельно: `API-SSO.md` (тот же keytab и SPN, один дополнительный блок Apache).

## Что должно быть настроено

| Что | Значение |
|---|---|
| Служебная учётка в AD | отдельный пользователь (например `krb-medportal`) без интерактивного входа, пароль не истекает |
| SPN | `HTTP/<хост>` строго на **одной** учётке: `setspn -Q HTTP/medportal.lissod.hospital` |
| Типы шифрования учётки | **AES128 и AES256** (вкладка «Учётная запись» → галочки «поддерживает шифрование Kerberos AES») |
| keytab на сервере | `/etc/apache2/medportal.keytab`, владелец `root:www-data`, права `640` |
| Realm | всегда ЗАГЛАВНЫМИ: `LISSOD.HOSPITAL` |
| `/etc/krb5.conf` | `default_realm = LISSOD.HOSPITAL`, `dns_lookup_kdc = true`, `rdns = false` |
| Время | сервер синхронизирован с DC (`chronyc tracking`), расхождение не больше 5 минут |
| Клиент | адрес входит в зону «Местная интрасеть» (Edge/Chrome) или в `network.negotiate-auth.trusted-uris` (Firefox); заходить нужно по имени из SPN, не по IP |

Создание keytab на DC:
```
ktpass /out medportal.keytab /princ HTTP/medportal.lissod.hospital@LISSOD.HOSPITAL /mapuser krb-medportal /crypto AES256-SHA1 /ptype KRB5_NT_PRINCIPAL /pass *
```
Команда меняет пароль учётки и повышает номер ключа (KVNO). Старый keytab после неё недействителен.

## Быстрая проверка

На сервере:
```bash
sudo klist -kte /etc/apache2/medportal.keytab            # какие ключи и какой KVNO
kinit <логин>@LISSOD.HOSPITAL
curl -s -o /dev/null -w "%{http_code} %{redirect_url}\n" --negotiate -u : "https://<хост>/site/sso"
```
Ожидается `302` на `/medadmin`. Адрес в кавычках обязательно (иначе `&` обрывает команду).

На клиенте (PowerShell):
```
klist purge
klist get HTTP/medportal.lissod.hospital
```
В строке «Тип шифрования KerbTicket» должно быть **`AES-256-CTS-HMAC-SHA1-96`**. Если там `RC4-HMAC(NT)` — см. ниже.

## Если вход перестал работать

Идти по порядку: симптом → причина → решение.

| Симптом | Причина | Решение |
|---|---|---|
| Браузер просит логин и пароль, в `klist get` билет есть, **тип шифрования билета RC4-HMAC** | У учётки службы в AD не включён AES (атрибут `msDS-SupportedEncryptionTypes` пуст или сброшен), DC шифрует билет ключом RC4, а в keytab только AES | В AD включить AES у учётки службы (см. ниже). Пароль и keytab менять не нужно |
| В `klist get` ошибка или билета нет | SPN не найден или назначен дважды, неверное имя, адрес открыт по IP | `setspn -Q HTTP/<хост>`: должна быть ровно одна учётка. Заходить по имени из SPN |
| В логе `Clock skew too great` | Расхождение времени сервер ↔ DC | Синхронизировать время (`chronyc`/`ntp`) |
| `Key version number ... not available`, `Decrypt integrity check failed`, `No key table entry` | Номер ключа или тип в keytab не совпадает с AD: учётке меняли пароль, пересоздавали её | Сравнить `klist -kte` с `kvno HTTP/<хост>@LISSOD.HOSPITAL`; создать keytab заново (`ktpass`) |
| `Permission denied` / keytab не читается | Слетели права после замены файла | `chown root:www-data`, `chmod 640`, `systemctl reload apache2` |
| `curl --negotiate` отдаёт 401 при верном keytab | В `krb5.conf` нет `default_realm` или realm написан строчными | Исправить `krb5.conf`, realm только заглавными |
| На сервере всё работает, в браузере нет | Адрес не в доверенной зоне, билет закэширован | Добавить адрес в зону, `klist purge`, перезапустить браузер |
| Блоки `Location /site/sso` пропали | Виртуальный хост переписан установщиком или вручную | `grep -rn GssapiCredStore /etc/apache2/`; вернуть блоки (ядро: `install.sh --sso`) |

### Разбор случая «билет RC4»

Признак: клиент получил билет (`klist get` не падает), но Apache его не принимает; в keytab строки `aes256-cts-hmac-sha1-96`
без `arcfour-hmac`, а в билете `RC4-HMAC(NT)`. Билет шифруется ключом службы того типа, который разрешён учётке в AD.
Если AES учётке не разрешён, DC выбирает RC4, а расшифровать его серверу нечем. Так бывает после сброса атрибутов учётки,
переноса её в другое подразделение, правки политик или обновления DC.

Решение, в графике:
1. «Active Directory — пользователи и компьютеры» → найти учётку службы (какая именно — покажет `setspn -Q HTTP/<хост>`).
2. Свойства → вкладка «Учётная запись» → отметить «Эта учётная запись поддерживает 128-битное/256-битное шифрование Kerberos AES» → OK.
   Если «отказано в доступе» — открыть оснастку от имени администратора домена.

То же в PowerShell:
```powershell
Set-ADUser krb-medportal -KerberosEncryptionType AES128,AES256
Get-ADUser krb-medportal -Properties msDS-SupportedEncryptionTypes | fl msDS-SupportedEncryptionTypes   # ожидается 24
```
3. На клиенте `klist purge`, перезапустить браузер, снова `klist get HTTP/<хост>` — в билете должен быть `AES-256`.
   Изменение доходит до всех DC репликацией, это может занять минуту-две.

Номер ключа (KVNO) и keytab при этом не меняются: ключ AES256 уже лежит и в AD, и в keytab.
Откат на RC4 (временный, не рекомендуется): создать keytab с `/crypto ALL` и в `krb5.conf` сервера добавить
`allow_weak_crypto = true`. RC4 на контроллерах домена постепенно отключают, поэтому правильное решение — AES.

## Подробный лог Apache

Ошибки GSSAPI в обычном логе не видны. Для диагностики:
```apache
LogLevel auth_gssapi:debug
```
(в виртуальный хост), затем `sudo systemctl reload apache2`, один вход и `sudo tail -f /var/log/apache2/error.log`.
После диагностики уровень лога вернуть обратно.

## Роли после входа

SSO только подтверждает личность. Роли выдаются по группам каталога из «Групп доступа» (см. `STAFF-LOGIN.md`);
проверка компонента `ldap`: `php yii ldap/test <логин>`. Если вход проходит, но доступа в `/medadmin` нет, смотрите роли, а не Kerberos.
