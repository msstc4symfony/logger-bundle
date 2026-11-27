# Архитектура

## Три точки проводки

Проводка бандла держится на трёх файлах, которые обязаны оставаться в синхроне:

1. **`src/LoggerBundle.php`** — `AbstractBundle` с алиасом `msstc4symfony_logger`.
   `configure()` описывает дерево конфигурации (`application_name`,
   `component_name` — непустые строки (`stringNode()`, int/bool отклоняются, как в
   tracing/metrics), `exception_classes`; каждый элемент `exception_classes` —
   существующий класс `Throwable`), `loadExtension()` импортирует `services.php` и
   кладёт значения в параметры контейнера `msstc4symfony_logger.application_name`,
   `.component_name`, `.exception_classes` (их читают `JsonFormatter`,
   `LoggerIntegration`, `ExceptionFilterDecorator` через `#[Autowire(param:)]`).
   `build()` добавляет компилятор-пасс `AddExceptionFilterPass`.
2. **`src/Resources/config/services.php`** — явная регистрация сервисов
   (`JsonFormatter`, `SwitchFormatter`, `Framework\Sentry\Integration\LoggerIntegration` (только если установлен `sentry/sentry`), пять процессоров с тегом
   `monolog.processor`: `ConsoleProcessor`, `EnvironmentProcessor`,
   `ExceptionContextProcessor`, `UserProcessor`, `WebProcessor`) с
   `autowire`/`autoconfigure` и биндингами `$batchMode`/`$includeStacktraces`.
   Автосканирования каталога нет: новый процессор или форматтер нужно добавить
   в этот файл. Заодно файл задаёт параметр `msstc4symfony_logger.unknown`,
   на который ссылаются дефолты `%env(default:…)%`.
3. **`src/DependencyInjection/CompilerPass/AddExceptionFilterPass.php`** — обходит
   все `ContainerBuilder`-определения, чей id начинается с `monolog.logger`,
   пропускает абстрактные и уже задекорированные сервисы и оборачивает
   остальные в `ExceptionFilterDecorator`. Так фильтрация исключений работает
   для *каждого* канала без индивидуальной настройки.

## Поток фильтрации исключений

`ExceptionFilterDecorator` (`src/Framework/Monolog/Handler/`) — это декоратор
`Psr\Log\LoggerInterface` (не Monolog-хендлер, несмотря на директорию).
В `log()` он смотрит на `$context['exception']`: если это инстанс любого
класса из `msstc4symfony_logger.exception_classes`, вызов молча гасится —
**кроме** `debug()`, который проходит всегда. Проверка через
`array_any()` (PHP 8.4, на 8.2/8.3 — из `symfony/polyfill-php84`). Асимметрия `debug()` — осознанное
решение; при добавлении нового уровня логирования её нужно сохранить.

## Пара форматтеров

- **`SwitchFormatter`** выбирает между `monolog.formatter.line` (человекочитаемый)
  и `JsonFormatter` по условию: `PHP_SAPI === 'cli'` (или нет текущего
  `Request`) **и** непустой env `HUMAN_READABLE`.
- **`JsonFormatter`** расширяет `Monolog\Formatter\JsonFormatter` и после
  нормализации записи:
  - добавляет `application`/`component` из
    `msstc4symfony_logger.application_name`/`.component_name` (дефолт —
    env `APPLICATION_NAME`/`COMPONENT_NAME`, при отсутствии `unknown`);
  - `$appendNewline` по умолчанию `true`: одна запись — одна строка для
    line-based шиппера (Loki, Fluent Bit, ELK);
  - переносит `count`/`size`/`duration` (int/float) и `id`/`status`
    (приводятся к строке) из `context` в отдельный `metrics`;
  - пустые `context`/`extra`/`metrics` сериализует как `{}` через `stdClass`,
    а не `[]`.

## Контекстно-зависимые исключения

`ExceptionContextProcessor` обходит цепочку `$context['exception']`
(`getPrevious()`, защита от цикла через `spl_object_hash`) и мержит
`getContext()` каждого исключения, реализующего
`ContextAwareExceptionInterface`, в контекст записи лога. Потребители
подключают `ContextAwareExceptionTrait` для готовой реализации
`getContext()`/`setContext()`.

## Опциональность Sentry-интеграции

`Framework\Sentry\Integration\LoggerIntegration` — **opt-in**: не автоконфигурируется,
потребитель сам добавляет её в `sentry.options.integrations`
(`config/packages/sentry.yaml`). Она добавляет теги `application`/`component`
в каждое событие Sentry через `Scope::addGlobalEventProcessor()`. Процессор
статичен и при каждом событии берёт интеграцию из клиента текущего хаба
(`SentrySdk::getCurrentHub()->getIntegration(self::class)`); нет клиента или
интеграции — событие уходит без тегов. Покрыто `LoggerIntegrationTest`.

После Task 9 `sentry/sentry` — **require-dev** в обоих манифестах
(`composer.json` и `composer-ci.json`), поэтому класс
`Sentry\Integration\IntegrationInterface` резолвится на обоих путях и файл
полностью анализируется PHPStan на обоих манифестах (исключение из
`phpstan.dist.neon` убрано). Причина и история — в
[`tooling.md`](tooling.md) и [`known-issues.md`](known-issues.md).
Rector тоже обрабатывает `src/Framework/Sentry/` (общий `rector.php` из `bundle-standard`
без исключений; с 2026-10-01 UTC).

## Не-final классы

Нет: все конкретные классы бандла `final`; не-final только интерфейс `ContextAwareExceptionInterface` и трейт `ContextAwareExceptionTrait`.

## Раскладка (с 2.0, bundle-standard v3)

| Слой | Каталог | Что | Зависит от |
|---|---|---|---|
| Application | `src/Application/Exception/` | `ContextAwareExceptionInterface`/`Trait` — контракт исключений приложения | — |
| Framework | `src/Framework/Monolog/{Formatter,Handler,Processor}/`, `src/Framework/Sentry/Integration/` | точки расширения, которые вызывает хост-библиотека: formatter'ы, processor'ы, декоратор handler'ов (Monolog), `LoggerIntegration` (Sentry SDK вызывает `setupOnce()`) | Application |
| DependencyInjection | `src/DependencyInjection/CompilerPass/` | `AddExceptionFilterPass` | Framework |
| BundleRoot | `src/LoggerBundle.php` | конфиг-дерево, параметры | DependencyInjection |

По спеку этапа B (п. 5, уточнение 2026-10-19 UTC): `LoggerIntegration` — плагин, который вызывает Sentry SDK
(`sentry.options.integrations`), а не адаптер, который вызывает бандл, поэтому `Framework`. Публичный API — README «Public API»; `@internal`: `JsonFormatter`,
`ExceptionFilterDecorator`, processor'ы, `AddExceptionFilterPass`. Примеры конфигов в `doc/*.yaml` ссылаются на
FQCN — при переносе классов править и их.

## Поля верхнего уровня из extra (2.1.0, 2026-10-22 UTC)

`json_top_level_extra` (список непустых строк, по умолчанию пуст) → параметр `msstc4symfony_logger.json_top_level_extra`
→ аргумент `JsonFormatter::$topLevelExtra`: перечисленные ключи `extra` переносятся в конец записи (после сбора
`metrics`), отсутствующие пропускаются, `null` и массивы переносятся как есть, опустевший `extra` пишется `{}`. Конфиг
приводит список к list (`array_values`, YAML-карта иначе дала бы ключи) и отвергает пустые и пробельные ключи. Имена полей записи запрещены конфигом —
список в `DependencyInjection\JsonRecordFields::ALL` (deptrac: BundleRoot → Framework нельзя), тест
`testTheReservedFieldsAreTheFieldsOfARecord` сверяет его с реальной записью. Цель — `trace_id`/`span_id` tracing-bundle
на верхнем уровне (Loki: `| json | trace_id=…` вместо `extra_trace_id`).
