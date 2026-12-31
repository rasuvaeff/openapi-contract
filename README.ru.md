# rasuvaeff/openapi-contract

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/openapi-contract/v)](https://packagist.org/packages/rasuvaeff/openapi-contract)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/openapi-contract/downloads)](https://packagist.org/packages/rasuvaeff/openapi-contract)
[![Build](https://github.com/rasuvaeff/openapi-contract/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/openapi-contract/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/openapi-contract/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/openapi-contract/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/openapi-contract/actions/workflows/static-analysis.yml)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

[English version](README.md)

Framework-neutral валидация PSR-7 request/response exchanges по контрактам
OpenAPI 3.0, 3.1 и 3.2.

> Используете AI-ассистента? [llms.txt](llms.txt) — компактный
> самодостаточный API-справочник пакета.

## Требования

- PHP 8.3 – 8.6
- реализации `psr/http-message` для валидируемых exchanges
  (`nyholm/psr7` — suggest для CLI-раннера и примеров:
  `composer require nyholm/psr7`)
- `psr/http-server-middleware` (PSR-15) и `psr/http-factory` (PSR-17) для
  `ContractMiddleware`
- `symfony/yaml` только для загрузки YAML-документов (suggest, не require)
- никаких расширений сверх `json`: `multipleOf` судится по десятичной
  записи, которой документ и сообщение записали числа (`64.1` — кратное
  `0.1`; `64.10000000000001` — нет), точно и независимо от того, загружен ли
  `ext-bcmath` — собственная арифметика бэкенда, читавшая распарсенные
  double и отвечавшая по-разному с расширением и без, не используется (#151)

## Установка

```bash
composer require rasuvaeff/openapi-contract
```

## Использование

### Загрузка контракта

`Contract` — immutable скомпилированный документ:

```php
use Rasuvaeff\OpenApiContract\Contract;

$contract = Contract::fromArray($document);
$contract = Contract::fromJson($json, source: 'openapi.json');
$contract = Contract::fromFile('openapi.yaml'); // нужен symfony/yaml
```

Загрузка fail-closed: неподдерживаемая версия OpenAPI бросает
`UnsupportedVersion`; неизвестный JSON Schema dialect, remote-ссылки,
неоднозначные path templates, дубли operation identity, документ без
операций ни в `paths`, ни в `webhooks`, и малформенные формы документа —
`InvalidContract`; parameter `content` и неподдержанные styles —
`UnsupportedSerialization`.
Каждый Schema Object, который прочтут валидаторы — у каждого параметра, у
каждого media type запроса и ответа, у каждого заголовка ответа и заголовка
multipart-части, — компилируется при сборке контракта, в том направлении, в
котором будет прочитан, поэтому схема, которую пакет не может вычислить
(assertion-ключевое слово вне матрицы поддержки вроде `contentSchema`,
`$schema` с другим диалектом, `exclusiveMinimum` числом под OAS 3.0,
`pattern`, который бэкенд не разбирает, — на любой глубине), это
`InvalidContract` из фабрики и никогда — из `validate*()`.

Каждое исключение пакета реализует `ContractException`, так что пакет можно
поймать одним типом: `InvalidContract` (и под ним `UnsupportedVersion`,
`UnsupportedSerialization`), `InvalidLimits`, `UnknownOperation` и
`ContractViolation`. Базовые классы остались прежними —
`\InvalidArgumentException` и `\RuntimeException`, поэтому существующие catch
продолжают работать.

Заголовочный параметр с именем `Accept`, `Content-Type` или `Authorization`
игнорируется, как того требует спецификация: у этих трёх заголовков собственный
смысл в HTTP, а OpenAPI описывает их в других местах — согласование
представления через карту `content`, аутентификацию через схемы безопасности.
Под OAS 3.0 игнорируется и `requestBody` у `GET`, `HEAD` и `DELETE` — именно
это диалект велит делать потребителям; начиная с OAS 3.1 он разрешён и проверяется.

Каждый placeholder в path template обязан иметь
effective-параметр `in: path` с тем же именем и явным `required: true`; лишние
path-параметры отвергаются при компиляции контракта.

Объявления читаются строго, а не снисходительно. `requestBody`,
`parameters`, `content`, `encoding`, `headers` или Schema Object в форме,
которую пакет прочитать не может, — это `InvalidContract` на загрузке, а не
молча не проверяемая часть контракта, — и проверка доходит до каждой вложенной
схемы, поэтому нечитаемый `items` или член `properties` отвергается там, где
записан, а не на первом сообщении, которое до него дойдёт; булево поле,
записанное строкой
(`required: "true"`), отвергается, а не откатывается к значению по умолчанию;
схема со значением, которое JSON закодировать не может (`.nan` и `.inf` в
YAML), отвергается до того, как дойдёт до backend'а валидации; документ, чьи
`paths` не дают ни одной операции, отвергается, а не компилируется в
контракт, отвечающий `UnknownOperation` на любой запрос; а YAML-файл, который
не парсится, сообщается как `InvalidContract`, а не собственным типом
исключения парсера.

Соседи `$ref` читаются по диалекту, который объявил документ. В 3.0 они
игнорируются везде — спека говорит, что добавленные свойства Reference Object
«SHALL be ignored», а Schema Object в 3.0 содержит Reference Object, а не
схему 2020-12. Начиная с 3.1 Reference Object сохраняет только `summary` и
`description` (они перекрывают одноимённые поля цели), а соседи Schema Object
применяются *дополнительно* к тому, что приносит ссылка, как требует 2020-12:
`{$ref: Count, maximum: 10}` утверждает и `Count`, и maximum, и компилируется
в соответствующий `allOf`.

`fromFile()` дополнительно разрешает относительные `$ref` на соседние
JSON/YAML файлы. Каждый referenced-файл обязан оставаться внутри дерева
каталога entry-файла: абсолютные пути, URI-схемы, percent-encoded пути,
traversal и symlink escape отклоняются до какого-либо чтения, а ошибки
резолюции показывают пути относительно document root. У `fromArray()` и
`fromJson()` нет доверенного filesystem root — они принимают только
same-document ссылки.

Передайте `only:` в любую фабрику, чтобы скомпилировать только нужные операции,
по ключу:

```php
$contract = Contract::fromFile('openapi.yaml', only: ['listTags', 'GET /health']);
```

Остальные операции путей и webhooks документа не компилируются, поэтому
неподдерживаемая не может отклонить документ; с запросом они тоже не
сопоставляются. Ключ, которого нет в документе, даёт `UnknownOperation`. Корневые
servers и security schemes компилируются всегда. Это для клиента нескольких
операций, а не для middleware: запрос к невыбранному конкретному пути может
сопоставиться с выбранным шаблонным.

`Operation` также несёт аннотации `summary`, `description`, `tags`, `deprecated` и
`extensions` (собственные поля `x-*` операции, как написаны; поля Path Item в них
не входят), а параметр — свои `description` и `deprecated`; валидация их не читает.

Документы ограничены бюджетами: размер в байтах, JSON
depth, глубина `$ref`, число узлов, в которое документ разворачивается, бюджет
резолюции ссылок, а для многофайловых документов — общие на весь граф бюджеты
числа файлов, байтов и узлов. Именно узловой бюджет ограничивает YAML: якоря и
алиасы делают узлы из ничего, поэтому файл, спокойно проходящий по байтам,
может развернуться в сотни миллионов узлов. Бюджет резолюции
(`resolvedNodes`) ограничивает работу инлайнинга: компонент, общий для многих
операций, посещается по разу на каждое использование, поэтому большое
описание стоит больше резолюции, чем в нём узлов — REST API GitHub на 1 239
операций требует около 360 000 из миллиона по умолчанию.

#### Бюджеты

`Limits` несёт бюджеты, которые задаёт вызывающая сторона; его принимает
каждая фабрика:

```php
use Rasuvaeff\OpenApiContract\Limits;

$contract = Contract::fromFile('openapi.yaml', new Limits(
    documentBytes: 40 * 1024 * 1024,   // по умолчанию 10 MiB
    messageBodyBytes: 8 * 1024 * 1024, // по умолчанию 1 MiB
    documentFiles: 256,                // по умолчанию 64
    documentNodes: 20_000_000,         // по умолчанию 5 000 000
    resolvedNodes: 4_000_000,          // по умолчанию 1 000 000
));
```

Бюджет — это политика, а не вердикт. Тело больше `messageBodyBytes` даёт
`request.body.too_large` / `response.body.too_large`, и этот код означает, что
валидатор отказался читать тело, — а не что сообщение признано неверным. Гейт,
отвергающий по `isValid()`, иначе отверг бы трафик, который никто не проверял:
приложению с законно большими телами следует поднять бюджет, а не читать это
нарушение как отказ. Дефолты малы намеренно — неограниченное чтение внутри
middleware это denial of service. Бюджет меньше 1 отвергается
`InvalidLimits` — `\InvalidArgumentException`, реализующим `ContractException`.

### Операции и matching

```php
foreach ($contract->operations() as $operation) {
    // Operation: key, operationId, method, path, parameters, requestBody,
    // responses, security, servers, dialect, webhook, summary, description,
    // tags, deprecated, extensions
}

$matched = $contract->match($request);        // MatchedOperation|null
$matched = $contract->requireMatch($request); // бросает UnknownOperation
$operation = $contract->operation('pets.get'); // бросает UnknownOperation

// Response Object, в который резолвится статус — точный код, затем диапазон
// NXX, затем `default`, — ровно так же, как его выбирает валидация ответа;
// null, если статус не объявлен или вовсе не является HTTP-статусом.
$declared = $operation->responseFor(404); // ['key' => '4XX', 'definition' => [...]] | null
```

Identity операции — `operationId`, если он есть, иначе стабильный
`METHOD /path`. `Operation` — это read model: контракт собирается компиляцией
документа, и шейпы, которые конструктор принимает, это выход компилятора, а
не проверяемый вход — ни один публичный путь не валидирует собранную руками
операцию. Конструктор при этом — публичный API, потому что потребители
собирают операции руками в своих тестах: он append-only (минорный релиз может
добавить параметр с дефолтом в конец, но не переставить и не убрать), поэтому
вызывать его нужно именованными аргументами. Шейпы, которые импортирует
потребитель — `CompiledParameter`, а для `$requestBody`/`$responses`
`CompiledRequestBody`/`CompiledResponses`, — для него доступны на чтение, и
минорный релиз может добавить в них ключи. `CompiledRequestBody` и
`CompiledResponses` — это Request Body Object и Responses Object в том виде,
в каком их оставляет компилятор: каждый `$ref` на пути к схеме разрешён,
`required` — булево, `content` ключуется media type, `encoding` и `headers` —
именем свойства и заголовка, а каждая `schema` — булево или карта ключевых
слов (пустая карта — неограниченная схема); что документ написал рядом с
этими ключами, сохраняется как есть. Схему, ссылающуюся на саму себя —
дерево, чьи `children` тоже деревья, тред, вложенную ошибку, — инлайном не
записать, поэтому члены каждого цикла ссылок сохраняются как `$defs` схемы,
названные по их JSON Pointer (`#/components/schemas/Node` становится
`components.schemas.Node`, член другого файла — `a.json:Node`), а обратная
ссылка на них — локальный `{$ref: '#/$defs/…'}`, несущий `type` (в OAS 3.0 вместе с `nullable`) и `format`
цели; схема, с которой цикл начинается, инлайнится там, где встречена
впервые, и заодно сохраняется как def. `$ref`-ветвь `oneOf`/`anyOf` с
`discriminator` сохраняется тем же локальным `$ref` на любой глубине, чтобы
ветвь удержала имя компонента, с которым диагностика сверяет значение
дискриминатора; ветвь, написанная inline, остаётся inline. У схемы без
цикла, общего компонента и дискриминированного union `$defs` нет. Цикл
ссылок вне схемы — Path Item или Response, доходящий до самого себя, —
отвергается, как и цикл, в котором нет ни одной схемы.

Компонент, достигнутый повторно в любом месте документа — DAG из общих
компонентов, каким является крупная секция `components`, — тоже не
разрешается дважды: первое разрешение хранится на весь документ, а каждое
дальнейшее использование ниже уровня, который читают wire-декодеры
(значения `properties`, `items`, `additionalProperties` самой схемы и её
прямых свойств), становится тем же локальным `{$ref: '#/$defs/…'}`, причём
определения, до которых он доходит, едут с ним, чтобы ссылки разрешались.
Использования, с которых декодеры читают словари, остаются
проинлайненными: отложенный узел несёт только `type`, `nullable` и `format`.
Опубликованный Stripe `spec3.json` (8 МБ, OAS 3.0, несколько крупных схем,
достигаемых сотнями других) так грузится с лимитами по умолчанию:
определение компилируется один раз для всех схем, которые его несут, и 612
операций занимают около 9 секунд и 350 МиБ (PHP 8.5, одно ядро).
 `CompiledResponses` ключуется кодом
статуса так, как его читает PHP (`"200"` это `int 200`), диапазоном `NXX`
или `default`. Скомпилированные параметры несут
`allowReserved` именно для таких потребителей: валидация его не читает, потому
что значение, оставившее reserved-символ незакодированным, неотличимо от
разделителя, на который оно похоже, — пакет читает такой query ровно так же,
как его прочитает SAPI, — а потребитель, который рендерит значение query, не
выведет его из схемы и без него не решит, кодировать ли reserved-символы. Параметры Path Item и Operation
сливаются по паре «location + name», и объявление операции заменяет
объявление Path Item для той же пары, как требует спека; одна и та же пара,
объявленная дважды *внутри* одного списка, отвергается: параметр уникален по
имени и расположению, а прочитать любое из двух объявлений значит молча
потерять другое. Имена заголовков сравниваются без учёта регистра, поэтому
`X-Trace` и `x-trace` — один параметр. Скомпилированные параметры сохраняют объявленные
`example`/`examples` как аннотации: валидация их игнорирует, а пакет
генераторов использует в детерминированной example-фазе. Example Object,
до которого ведёт `$ref`, разрешается; то, что лежит *внутри* примера, — это
данные, и они сохраняются ровно как написаны, включая члены, похожие на
`$ref`; так же с `default`/`const`/`enum` схемы и с любыми расширениями. `MatchedOperation` несёт операцию и сырые path-параметры из
URI. Matching учитывает server base paths, предпочитает конкретные пути
шаблонным и режет путь по сырому `/` до того, как декодирует каждый сегмент
ровно один раз, — поэтому percent-закодированный разделитель остаётся частью
своего сегмента и никогда не становится границей: `/pets/a%2Fb` совпадает с
`/pets/{name}`, где `name` декодируется в `a/b` — значение, которое получит
приложение, — а `/a%2Fb/x` не совпадает с `/a/b/x`. Завершающий слэш — часть пути: `/pets` и `/pets/` это разные ресурсы, как их
и различает RFC 3986. Placeholder
может делить сегмент с литералами (`/report.{format}`, `/v{version}/items`,
`/{a}-{b}`); литеральные части сопоставляются так, как записаны.

#### Webhooks

Карта `webhooks` OpenAPI 3.1 и новее тоже компилируется — по одной `Operation` на
каждый метод, объявленный записью, — а доставка проверяется по имени, под
которым её знает получатель:

```php
$result = $contract->validateWebhook('payment.completed', $request);
$result = $contract->validateWebhook('payment.completed', $request, $response); // весь обмен

foreach ($contract->webhooks() as $name => $operations) {
    // 'payment.completed' => [Operation, ...], в порядке документа
}
```

Webhook — это Path Item без пути: нет шаблона, нет path-параметров
(`in: path` отвергается как `InvalidContract`), нет сопоставления
серверов — URL доставки принадлежит получателю, и ничто в нём не называет
webhook, поэтому `match()` его никогда не вернёт, а `operations()`
перечисляет только path-операции. Всё остальное — обычный конвейер
запроса: `parameters` в query, header и cookie, `requestBody` по media
type и `responses` для того, что ответил получатель, — они проверяются,
когда ответ передан рядом с запросом. Identity webhook-операции —
`operationId`, если он есть, иначе `WEBHOOK <METHOD> <name>`; по этому
ключу она доступна через `operation()` и `validateResponse()`, несёт ключ
карты в `Operation::$webhook` (`null` у path-операции), а её нарушения
указывают в документ под `/webhooks/<name>`. Доставка с именем, которого
документ не объявляет, или методом, которого не объявляет запись, — одно
нарушение `request.operation.unknown`, как и несопоставленный запрос.
Начиная с 3.1 документ может объявлять только `webhooks`; документ без операций ни
в `paths`, ни в `webhooks` отвергается, как и документ 3.0 с членом
`webhooks`, которого в той версии нет.

Servers компилируются в полную модель (`Operation::$servers`): scheme, host,
port и base path с precedence operation > path > root и подстановкой
defaults у server variables. Absolute server ограничивает каждый компонент
URI, который запрос реально несёт, — нормализованные scheme, host и
effective port (`443` для `https`, `80` для `http`), поэтому одинаковый path
на двух hosts выбирает только правильную операцию; relative server и
path-only request URI остаются host-agnostic — запрос без authority
матчится только по пути и осознанно не отвергается за то, что не назвал host,
на который и не претендовал. Необъявленные переменные,
отсутствующий или вне-enum default, неподдержанные схемы и userinfo/query/
fragment в server URL отвергаются fail-closed при компиляции.
Когда path объявлен, но ни один server authority не совпал, валидация
возвращает `request.server.mismatch`, а не `request.operation.unknown`.

Параметры десериализуются там, где кодирование существует, и читаются как
пришли там, где его нет. Path-сегмент и query собраны из разделителей RFC
3986, поэтому значение с разделителем обязано быть экранировано, и RFC 6570
говорит как: оба percent-декодируются, а query — form-encoded content, поэтому
`+` это пробел. Cookie тоже декодируется: `$_COOKIE` декодирует любой SAPI;
его пары режутся по `;` (и необязательному пробелу, который RFC 6265 после
него допускает) и никогда по `&` — это обычный cookie-octet: `sid=abc&def` —
одна cookie со значением из семи символов. Строка с провода читается как
`integer` или `number` только когда пишет число по грамматике JSON-числа
(`-?(0|[1-9][0-9]*)(.[0-9]+)?([eE][+-]?[0-9]+)?`, ничего до и после): `.5`,
`5.`, ` 5`, `5\n` и `0x1A` остаются строками и не проходят схему, а целое за
пределами диапазона PHP сохраняет величину как float, а не насыщается.
**Значение заголовка читается дословно** — HTTP считает его непрозрачными
октетами, в реальном трафике его никто не экранирует, а декодирование
переписало бы значение, которое приложение получает нетронутым (`X-Path:
/a%20b` — это буквальный путь, `X-Discount: 50%` — не сломанный escape). Цена
названа явно: значение заголовка не может нести собственный разделитель стиля,
потому что экранировать его больше нечем.

`style: deepObject` читается так, как скобки читает PHP, то есть шире, чем его
определяет OpenAPI. Спецификация описывает объект из скаляров, а документы
используют стиль и для списков, вложенных объектов и объединений:

| В запросе | Значение |
|---|---|
| `f[a]=1&f[b][c]=2` | `{"a": 1, "b": {"c": 2}}` |
| `f[]=x&f[]=y`, `f[0]=x&f[1]=y` | `["x", "y"]`; индексы с пропуском — поля объекта, как и любой индекс там, где схема допускает объект и не допускает список |
| `f=5` | само значение, для объединения вроде числа или диапазона |

Каждое конечное значение получает тип своей схемы, найденной через `$ref`,
`allOf`, `anyOf` и `oneOf`. Если варианты дают ему несколько типов, побеждает
более узкое чтение, как и для `type: [string, integer]`: `5` — целое число.
Значение, указанное дважды, — `request.parameter.duplicate`; имя, которое
одновременно и значение, и контейнер, неверные скобки и вложенность глубже 64
уровней — `request.parameter.serialization`.

#### Типы значений в тексте сообщения

Текст получает тип из `type` своей схемы. Схема без него читается через `$ref`,
`allOf`, `anyOf` и `oneOf`, поэтому `?limit=5` — целое число при
`anyOf: [{type: integer}, {type: "null"}]`. Это верно для параметров, заголовков
ответа и частей, полей формы и текстовых частей, а также для элементов и полей
внутри них.

- Если все варианты — списки (или `null`), значение читается как список. Если
  рядом со списком допустимо одиночное значение или схема — составной объект,
  текст читается как одиночное значение; чтобы читать иначе, объявите `type`.
  Так, `?v=a,1` — не объект при `anyOf: [{type: object, …}, {type: "null"}]`,
  но объект при `type: [object, "null"]`. Параметр `deepObject` читается как
  объект в обоих случаях.
- Побеждает более узкое чтение, как и выше: текст, похожий на число, не
  пробуется ещё и как строка, поэтому строковый вариант для цифр не примет их
  рядом с более строгим числом.

### Схемы безопасности

```php
foreach ($contract->securitySchemes() as $name => $scheme) {
    // $scheme['type']: apiKey | http | mutualTLS | oauth2 | openIdConnect
    // apiKey: name, in — http: scheme, bearerFormat? — oauth2: flows —
    // openIdConnect: openIdConnectUrl
}
```

`components.securitySchemes` компилируется в immutable типизированную карту,
ключи которой — имена, на которые ссылаются требования `Operation::$security`;
потребителю не нужно перечитывать сырой документ, чтобы узнать, что `apiKey`
живёт в заголовке `X-Api-Key`. Каждая схема несёт `type` и ровно те поля,
которые определяет её тип: `apiKey` — `name`, `in` (`query`/`header`/`cookie`);
`http` — `scheme`, опционально `bearerFormat`; `oauth2` — `flows` с
объявленными потоками `implicit`/`password`/`clientCredentials`/
`authorizationCode` (в 3.2 ещё `deviceAuthorization`), у каждого свои URL и `scopes`; `openIdConnect` —
`openIdConnectUrl`; `mutualTLS` (кроме OpenAPI 3.0) — ничего больше.
Описания и расширения отбрасываются. Схема без поддерживаемого `type` или без
обязательного для типа поля fail-closed падает `InvalidContract` при
компиляции. Две вещи проверяются только по форме: `oauth2`-схема, чей объект
`flows` не объявляет ни одного потока, компилируется в пустой `flows`, а
URL-поля (`tokenUrl`, `authorizationUrl`, `refreshUrl`, `openIdConnectUrl`)
обязаны быть непустыми строками, но как URL не разбираются.

### OpenAPI 3.2

Документ `3.2.x` компилируется по правилам 3.1 плюс то, что добавила версия.
Всё ниже относится только к документам 3.2: под 3.0 и 3.1 те же поля
спецификации неизвестны, и пакет их пропускает, как и раньше.

```php
$contract = Contract::fromArray([
    'openapi' => '3.2.0',
    'info' => ['title' => 'Search', 'version' => '1'],
    'paths' => ['/orders' => [
        'get' => [
            'parameters' => [[
                'name' => 'filter',
                'in' => 'querystring',
                'content' => ['application/x-www-form-urlencoded' => ['schema' => [
                    'type' => 'object',
                    'properties' => ['page' => ['type' => 'integer']],
                    'additionalProperties' => false,
                ]]],
            ]],
            'responses' => ['200' => ['description' => 'ok']],
        ],
        'additionalOperations' => ['LINK' => ['responses' => ['204' => ['description' => 'linked']]]],
    ]],
]);

$contract->validateRequest(new ServerRequest('GET', '/orders?page=2'))->isValid(); // true
$contract->operation('LINK /orders')->method;                                      // 'LINK'
```

| Возможность | Как читается |
|---|---|
| `query` | операция как любая другая, ключ `QUERY /path` |
| `additionalOperations` | по операции на ключ, в webhooks тоже. Метод сравнивается в том регистре, в котором записан (`LINK` — не `link`); метод, у которого есть собственное поле, здесь отвергается |
| `in: querystring` | вся строка запроса как одно значение того единственного media type, который объявляет `content`: форма (`+` — пробел), JSON-тип или любой другой тип со строковой схемой либо без схемы (percent-decoding, `+` остаётся `+`). Пустой query считается отсутствующим. Несовместим с параметрами `in: query` и со вторым `in: querystring` |
| `style: cookie` | имя и значение берутся как пришли, без percent-decoding; `style: form` по-прежнему декодирует. `explode: false` с массивом или объектом отвергается |
| `deviceAuthorization` | OAuth-поток с `deviceAuthorizationUrl` и `tokenUrl` |
| `discriminator.defaultMapping` | называет ветвь, о сбоях которой сообщать, когда значения нет или оно не называет ни одной; как и весь `discriminator`, на вердикт не влияет |
| `components.mediaTypes` | `$ref` на Media Type Object внутри `content` разрешается |
| `$self` | абсолютный `$self` узнаётся в `$ref`, который его повторяет, — это ссылка внутри документа |
| `$schema`, `jsonSchemaDialect` | JSON Schema 2020-12 и два опубликованных диалекта 3.2: `…/oas/3.2/dialect/2025-09-17` и `…/2026-02-26` |

У нарушений параметра `in: querystring` location — `querystring`, а указатель
ведёт на схему внутри его `content`. В `Operation::$parameters` он несёт
`content`, а `schema` повторяет объявленную там схему. Вся строка запроса —
одно значение, поэтому API-ключ, переданный в query, — его часть: схема формы
с `additionalProperties: false` обязана объявить имя ключа.

Тело-последовательность читается как список. `schema` проверяет список
целиком, `itemSchema` — каждый элемент; индекс входит в instance path (`$[1].id`):

```php
$contract = Contract::fromArray([
    'openapi' => '3.2.0',
    'paths' => ['/events' => ['get' => ['responses' => ['200' => ['content' => [
        'text/event-stream' => ['itemSchema' => [
            'type' => 'object',
            'required' => ['event'],
            'properties' => ['event' => ['enum' => ['created', 'deleted']]],
        ]],
    ]]]]]],
]);
```

| Media type | Элемент |
|---|---|
| `application/jsonl` | один JSON-текст на строку; пустая строка — ошибка |
| `application/x-ndjson`, `application/ndjson` | то же, пустые строки пропускаются |
| `application/json-seq`, любой тип `+json-seq` | один JSON-текст после каждого record separator (RFC 7464); число или литерал без пробельного символа после него отвергается как обрезанный |
| `text/event-stream` | объект с `data` и, если событие их задаёт, `event`, `id` и `retry` (целое). Комментарии, неизвестные поля и события без `data` элементами не считаются. Последнее событие без завершающей пустой строки проверяется, хотя браузер его отбросил бы |
| `multipart/*`, кроме `multipart/form-data` | часть, по позиции, в запросах и ответах |

Multipart-тело читается по позициям, если объявлены `itemSchema`, либо `schema`
типа `array`, либо схема без типа, но с `items` или `prefixItems`, либо одни
позиционные encoding. Схема-объект по-прежнему читает запрос по именам частей.
Схема части — та, что на её позиции в `prefixItems`, затем `items`, затем
`itemSchema`; encoding — та, что в `prefixEncoding`, затем `itemEncoding`; из
encoding действуют только `contentType` и `headers`. Без `contentType`
принимается любой тип. JSON-часть декодируется, любая другая остаётся строкой и
читается как число или boolean там, где этого требует схема.

Последовательность, которую нельзя прочитать, даёт `request.body.decode` или
`response.body.decode`. Пустой ответ с последовательным media type, кроме
multipart, — список без элементов, а не `response.body.missing`. Строковая
`schema` без `itemSchema` по-прежнему описывает сырой текст, а без обеих тело не
читается. Тело всегда проверяется как целое сообщение в пределах
`messageBodyBytes`: поток, который не кончается, проверить нельзя.

Заголовок ответа `Set-Cookie` со схемой-массивом или схемой-объектом читается по
значению на строку заголовка. Массив содержит строки как есть; объект, которому
нужен `explode: true`, — cookie по именам, с атрибутами в значении
(`lang` → `en-US; Path=/`). Схема-объект без `explode: true`, строка без `=` и повтор имени дают
`response.header.serialization`.

Пока не поддерживается и отвергается при загрузке документа:

- `itemSchema` у любого другого media type и у диапазона (`*/*`), а также в
  `content` параметра `in: querystring`;
- `prefixEncoding` и `itemEncoding` у multipart-тела, которое читается по именам
  (`multipart/form-data`, диапазон, схема-объект), `encoding` у тела, которое
  читается по позициям, а также `encoding`, `prefixEncoding` и `itemEncoding`, вложенные в encoding;
- `contentSchema` в любой схеме, как и под 3.1, поэтому JSON внутри `data`
  события описывается только как строка;
- `$ref` на другой файл из документа, объявляющего `$self`, и ссылка на
  другой документ по его `$self`;
- требование безопасности, называющее схему по URI.

Path template, повторяющий имя параметра (`/a/{id}/b/{id}`), тоже отвергается:
3.2 запрещает это прямым текстом. Аннотации, добавленные в 3.2 (`summary` у
ответа, `deprecated` и `oauth2MetadataUrl` у схемы безопасности, `kind` и
`parent` у тега, `name` у сервера), на вердикт не влияют; у схемы безопасности
они отбрасываются вместе с остальными её аннотациями.

### Валидация exchanges

```php
use Rasuvaeff\OpenApiContract\ValidationResultFormatter;

$result = $contract->validateRequest($request);
$result = $contract->validateExchange($request, $response);
$result = $contract->validateResponse('pets.get', $response);

$result->assertValid(); // бросает ContractViolation при нарушениях
$diagnostics = (new ValidationResultFormatter())->format($result);

foreach ($result->violations as $violation) {
    // Violation: code, operation, location, instancePath, specPointer,
    // expected, actual, message, keyword
}
```

`ValidationResult` — immutable список `Violation` со стабильными кодами
(`request.parameter.missing`, `response.body.schema`, ...) и JSON Pointer в
OpenAPI-документ. Тело, не прошедшее схему, отчитывается по каждому
листовому сбою, а не одним нарушением на всё тело: каждое
`request.body.schema` / `response.body.schema` называет в `instancePath`
сбойный член (`$.age`, `$.children[2].name`, `$['a b']` для имени, не
являющегося идентификатором), в `keyword` — нарушенное утверждение
(`minimum`, `type`, `required`, ...; у всех остальных нарушений `null`) и
несёт в `expected` именно это утверждение — `{"minimum": 0}`, а не схему
media type. `required`-член, которого нет в значении, отчитывается по пути,
который у него был бы, с `null` в `actual`. Список ограничен двадцатью
листами в порядке бэкенда; лист, который одинаково сообщают две ветви
union, сообщается один раз; сбой самого значения — неверный `type` в корне,
`oneOf`, которому не подошла ни одна ветвь или подошли две, — сохраняет
`instancePath` `$`. Коды — контракт; число нарушений на тело и их пути —
диагностика, и потребитель, утверждавший ровно одно нарушение по телу с
`$`, теперь увидит больше. У `oneOf`/`anyOf` с `discriminator` диагностика
идёт по ветви, которую называет значение `propertyName` — через `mapping`
(как `$ref` или имя компонента), иначе по имени компонента, которое значение
пишет само, — вместо ошибок всех ветвей; значение, не называющее ни одной
ветви, — одно нарушение на члене-дискриминаторе с keyword `discriminator`.
Вердикт не меняется: все ветви по-прежнему вычисляются, как закреплено в
[Кодах нарушений](#коды-нарушений). Чтобы ветвь можно было назвать,
`$ref`-ветвь дискриминированного union компилируется в локальный
`{$ref: '#/$defs/…'}` — форму, которую принимает общий компонент, — а не
инлайнится; у ветви, написанной inline, имени нет, и она никогда не
выбирается. Выбор ответа: точный статус, затем `NXX`-диапазон, затем
`default`; неизвестный статус не порождает вымышленных body/header
нарушений. Объявленный response-заголовок проверяется на присутствие, если он
`required`, а присутствующий заголовок со `schema` декодируется стилем
`simple` (`explode` как объявлено; у многозначных array/object-заголовков
необязательные пробелы вокруг запятых отбрасываются) и валидируется в
направлении ответа
(`response.header.schema`, `response.header.serialization`); Header Object в
форме `content` или с не-`simple` стилем fail-closed даёт
`response.header.unsupported`, объявление заголовка `Content-Type`
игнорируется, как требует спецификация, а объявление без схемы проверяет
только присутствие. `readOnly`/`writeOnly` применяются направленно — что это
значит, см. [Проверка одной схемы](#проверка-одной-схемы). Root `security`
наследуется операциями, явный пустой список `security` делает операцию
анонимной, а получение credentials остаётся в пакете генераторов.

`validateResponse()` проверяет fixture ответа по identity операции без живого
request. Неизвестный ключ операции даёт одно структурированное нарушение
`response.operation.unknown`.

Request body с `application/x-www-form-urlencoded` декодируется по тем же
form-правилам, что и query-параметры, а свойство с объявленным в `encoding`
content type несёт вместо этого целый документ: JSON декодируется и
проверяется по схеме свойства, любой другой media type проверяется как строка,
которой он уже является. Свойство, у которого в `encoding` указан
`style: deepObject`, читается по правилам скобок выше, а его `contentType`
игнорируется. `multipart/form-data` поддерживает
ограниченный разбор частей, JSON и binary parts, повторяющиеся части-массивы и
`encoding` с content type и заголовками для свойства — объявленный заголовок
части обязан присутствовать при `required` и обязан удовлетворять своей схеме,
читается стилем `simple`, как заголовочный параметр запроса. Без content type в
`encoding` часть по умолчанию — `text/plain` для примитивов,
`application/octet-stream` для binary-строк, `application/json` для объектов,
а для массивов — умолчание типа элементов. Неподдержанные styles,
битые boundaries, повтор scalar parts и неверное содержимое parts отвергаются
fail-closed как `request.body.decode`.

Имя параметра, встретившееся больше одного раза там, где style допускает одно
значение, — это нарушение, а не значение. `?n=5&n=999` — корректно
сформированный query, смысл которого зависит от рантайма: PHP берёт последнее
вхождение, Go — первое, Node — оба. Прочитать любое из них означало бы
позволить запросу удовлетворить контракт одним значением и отдать приложению
другое. Развёрнутый список это не затрагивает: повтор имени там и есть смысл
стиля.

Карта `content` матчится по специфичности, а не по порядку, в котором записаны
её ключи: точный `type/subtype` выигрывает у `type/*+suffix`, тот — у
`type/*`, а тот — у `*/*`; порядком объявления решаются только равные по
специфичности ключи. Wildcard, записанный выше точного media type, значит то
же самое, что записанный ниже него.

Объявленный не-JSON media type с любой стороны (`text/plain`, `text/csv`,
`application/octet-stream`, ...) проверяется настолько, насколько позволяет
схема: без схемы body непрозрачно и проходит; со строковой схемой
(`type: string`, с `minLength`/`maxLength`/`pattern` и любым проверяемым `format`) сырое тело
проверяется как это строковое значение (`request.body.schema` /
`response.body.schema`); любая другая схема (например, XML-объект) не может
быть проверена по недекодированному телу и отвергается fail-closed как
`request.body.unsupported` / `response.body.unsupported`. Необъявленный media
type по-прежнему даёт `request.body.media_type` / `response.body.media_type`.

Ответ, который объявляет схему и приходит с пустым телом, даёт
`response.body.missing` — зеркало `request.body.missing`. Исключены статусы,
которые по определению не несут тела: `204`, `304` и любой ответ на запрос
`HEAD`, а также media type без схемы и безусловная булева схема.

При валидации body seekable PSR-7 stream читается с начала, после чего его
исходная позиция восстанавливается, в том числе при ошибке чтения. Если body
нужно проверить, но stream не поддерживает seek, validator не читает его и
возвращает `request.body.non_seekable` или `response.body.non_seekable`.
Body больше настроенного `messageBodyBytes` (по умолчанию 1 MiB) даёт
соответствующее нарушение `request.body.too_large` или
`response.body.too_large` — оно говорит, что тело не читали, а не что оно
неверно.
JSON-тело декодируется с бюджетом вложенности в 64 уровня; тело глубже
отчитывается как `request.body.json` / `response.body.json` — декодер не
отличает переполнение бюджета от битого JSON, поэтому код говорит «not valid
JSON» там, где точнее было бы «не прочитано». Бюджет не настраивается.
`ValidationResultFormatter` выводит все нарушения в стабильном порядке,
ограничивает поля, глубину, число элементов и expected/actual и печатает
строку `keyword`, где он задан. Значение печатается только там, где его имя
можно проверить: нарушение по телу целиком — instance path `$` —
редактируется целиком, потому что имена его полей принадлежат приложению и
проверять нечего, и так же cookie, которая по определению носитель
credentials, как бы документ её ни назвал, и значение `in: querystring`,
оставшееся строкой, — это весь query. Нарушение по телу, называющее
свой член, печатается как параметр: каждый член, чьё имя совпадает с
credential-паттерном (`authorization`, `api_key`, `token`, `secret`,
`password`, `cookie`), заменяется, а член или параметр, чей собственный путь
совпадает, редактируется целиком — `$.age` печатает `-1`, `$.password` и
`$.user.token` печатают `[redacted]`. `ContractViolation` использует тот же
вывод.

### Проверка одной схемы

`Contract::accepts()` отвечает для одного Schema Object этого документа на
вопрос, который задаёт валидация: удовлетворяет ли значение схеме? Это та же
скомпилированная схема и тот же бэкенд, которыми пользуются
`validateRequest()` и `validateResponse()`, и кэш компиляции контракта
переиспользуется — проверка многих значений по одной схеме компилирует её
один раз.

```php
use Rasuvaeff\OpenApiContract\SchemaDirection;

$schema = $contract->operation('pets.create')->parameters[0]['schema'];

$contract->accepts(42, $schema);                             // направление request
$contract->accepts($value, $schema, SchemaDirection::Response);
```

Направление — не украшение. Свойство `readOnly` не обязательно в запросе, а
`writeOnly` — в ответе: до того, как значение судят, свойство теряет свою
запись в `required` для чужого направления и сохраняет подсхему — оно
остаётся объявленным и типизированным, поэтому запрос, несущий `readOnly`
`id`, судится по схеме `id`, а закрытый объект (`additionalProperties: false`)
по-прежнему его принимает, ровно как в обеих спецификациях («the required
will take effect on the response only»). Перезапись рекурсивно проходит
`properties`, `patternProperties`, `propertyNames`, `items`, `prefixItems`,
`contains`, `dependentSchemas`, `unevaluatedProperties`, `unevaluatedItems`,
`additionalProperties`, условные ключевые слова (`if`, `then`, `else`),
композиционные ключевые слова и `$defs`, не трогает `not`, и именно из-за неё
одно и то же значение и одна и та же
схема отвечают по-разному в двух направлениях.

`SchemaDirection::foreignFlag()` называет флаг, свойства с которым направлению
не принадлежат: `readOnly` для запроса, `writeOnly` для ответа.

Сама перезапись экспортирована, чтобы потребитель, который строит значения
для одного направления, строил их по той схеме, по которой их проверят, а не
по копии правила:

```php
$check = new SchemaCheck();
$requestSchema = $check->effective($schema, SchemaDirection::Request);
```

`effective()` возвращает ровно то, что компилируют валидаторы — неподвижную
точку самой себя, независимую от диалекта, с каждым членом, который она не
читает, переданным как записан.

Значение судится так, как бэкенд читает JSON: объект — это `stdClass`, каким
его отдаёт `json_decode()` без `associative: true`. Ассоциативный массив PHP —
это JSON-*массив*, который не примет ни одна схема `type: object`. Параметр
едет по проводу строкой и декодируется до того, как его судят, — передавать
надо декодированное значение, а не проводное написание.

Потребитель, у которого есть `Operation` и нет контракта, берёт `SchemaCheck`
и называет диалект, который несёт операция:

```php
use Rasuvaeff\OpenApiContract\SchemaCheck;

$operation = $contract->operation('pets.create');
$check = new SchemaCheck();

$check->accepts($value, $schema, $operation->dialect);
```

`Operation::$dialect` заполняет компиляция из версии `openapi` документа —
`SchemaDialect::OpenApi30`, `OpenApi31` или `OpenApi32`, — потому что
диалект решает, как читается схема: 3.0 пишет nullability как
`nullable: true`, а исключающие границы булевыми, 3.1 и 3.2 — типом-объединением и
числами. Схема, которую диалект прочитать не может, поднимает
`InvalidContract`, а не читается молча как что-то другое.

Две вещи, с которыми может столкнуться схема, написанная руками, и не может
схема из документа — компилятор решает их при загрузке. `$ref` резолвится
только внутри самой схемы (`#/$defs/…`); ссылка на `#/components/…`, в другой
файл или на URL поднимает `InvalidContract`. Схема, которую нельзя закодировать
в JSON — `NAN`/`INF`, битый UTF-8, больше 512 уровней вложенности, — тоже
поднимает `InvalidContract`, как и список там, где ожидался объект. Кеш
компиляций за обоими методами ключуется схемой и не вытесняется: `Contract`
держит конечное число схем, а `SchemaCheck`, которому скармливают бесконечный
поток различных схем, растёт вместе с ним — один экземпляр на документ, а не
на генератор.

`SchemaCheck::isMultipleOf($value, $divisor)` — сам вердикт `multipleOf`,
статический и экспортированный для потребителя, которому его нужно
предсказать: генератор, решающий, допускает ли `number`-ветвь `oneOf` целое,
которое он собирается оставить в `integer`-ветви, спрашивает здесь, а не
держит вторую копию правила. Судит по десятичной записи чисел (`64.1` —
кратное `0.1`, `64.10000000000001` — нет), точно, на любой машине.

`SchemaCheck::assertsFormat($type, $format)` говорит, проверяет ли контракт
`format` у значения этого JSON-типа или считает его аннотацией: `date-time`,
`email`, `uuid`, `hostname` у строки и `int32`/`int64` у целого — проверки;
`phone`, `byte`, `binary`, `password` и собственные форматы документа —
аннотации, и им удовлетворяет любая строка. Ответ читается из списка
форматов самого валидатора, поэтому генератор, решающий, подойдёт ли
обычная строка, спрашивает здесь, а не держит копию.

### PSR-15 middleware

`ContractMiddleware` валидирует каждый входящий запрос против контракта внутри
PSR-15-пайплайна. Что происходит при нарушении, решает замыкание — оно
получает список нарушений и запрос и отвечает либо PSR-7-ответом (короткое
замыкание пайплайна), либо `null` (пропустить запрос дальше):

```php
use Rasuvaeff\OpenApiContract\ContractMiddleware;

// Только наблюдение: ничего не блокируется, обработчик по умолчанию — no-op.
// Дефолт наблюдает молча: пакет не тянет зависимость PSR-3 и сам ничего не
// записывает — для log-only подключите замыкание, как ниже.
$observe = new ContractMiddleware($contract);

// Строгий режим: нарушающий контракт запрос не доходит до handler'а и
// получает 400 с телом application/problem+json из стабильных полей нарушения.
$strict = ContractMiddleware::strict($contract, $responseFactory);

// Своя политика: лог, счётчик, 429 — или null, чтобы пропустить.
$custom = new ContractMiddleware(
    $contract,
    static function (array $violations, $request): ?ResponseInterface {
        $logger->warning((new ValidationResultFormatter())->format(new ValidationResult($violations)));

        return null;
    },
);
```

Тело строгого 400 несёт `code`, `operation`, `location`, `instancePath` и
`message` каждого нарушения — но никогда `expected`/`actual`: правила их
редакции принадлежат форматтеру и не пережили бы сырой JSON-дамп.
Валидация ответов в middleware сознательно не входит: middleware не может
отклонить ответ, не подменив ответ приложения, поэтому double-pass — дело
вызывающего (`validateExchange()` после handler'а) или CLI-раннера ниже.

### CLI-раннер фикстур

`bin/openapi-contract` валидирует каталог JSON-фикстур против одного
документа-контракта и возвращает CI-friendly код выхода:

```bash
vendor/bin/openapi-contract openapi.yaml tests/api-fixtures
```

Каждая фикстура `*.json` в каталоге — одно сообщение: только запрос или
целый exchange:

```json
{
    "request": {
        "method": "GET",
        "uri": "https://api.test/pets/7",
        "headers": {"X-Tenant": "public"},
        "body": "..."
    },
    "response": {
        "status": 200,
        "headers": {"Content-Type": "application/json"},
        "body": "{\"id\":7}"
    }
}
```

`headers` и `body` опциональны с обеих сторон; уберите член `response` —
будет валидация только запроса. Отчёт — по строке `PASS`/`FAIL` на фикстуру
(сортировка по имени файла), под каждой неудачей — сдвинутый вывод
форматтера, в конце — `N passed, M failed`. Коды выхода: `0` — все фикстуры
держат; `1` — фикстура нарушает контракт или сама некорректна; `2` —
ошибка использования (неверные аргументы, не загружающийся контракт,
каталог без `*.json`-фикстур — fail closed: пустой прогон не должен
выглядеть зелёным).

### Коды нарушений

Полный набор. Код — стабильный идентификатор, по которому можно ветвиться;
текст сообщения, который рядом рендерит `ValidationResultFormatter`, —
диагностика, и он может быть переформулирован в любом релизе, поэтому пинить
надо коды, а не текст.

| Код | Когда |
|---|---|
| `request.operation.unknown` | запросу не соответствует ни одна операция, или `validateWebhook()` получил имя либо метод, которых документ не объявляет |
| `request.server.mismatch` | путь совпал, но ни один объявленный server — нет |
| `request.parameter.missing` | отсутствует `required`-параметр |
| `request.parameter.duplicate` | имя несёт больше одного значения там, где style допускает одно |
| `request.parameter.serialization` | значение параметра не разбирается в своём style |
| `request.parameter.schema` | значение параметра не удовлетворяет схеме |
| `request.body.missing` | `required`-тело пустое |
| `request.body.media_type` | media type тела не объявлен (или у тела нет годного content) |
| `request.body.json` | JSON-тело не парсится |
| `request.body.decode` | form-, multipart-тело или тело-последовательность не декодируется как объявлено |
| `request.body.schema` | тело не удовлетворяет схеме — по нарушению на каждый сбойный член, с `keyword` |
| `request.body.unsupported` | не-JSON и не-form media type несёт схему, которую нельзя проверить на недекодированном payload |
| `request.body.too_large` | тело больше настроенного `messageBodyBytes`, поэтому не читалось |
| `request.body.non_seekable` | поток тела нельзя перемотать, поэтому он не вычитывается |
| `request.body.unreadable` | поток тела сообщает, что не закончился, и читает пусто |
| `response.operation.unknown` | `validateResponse()` получил ключ операции, которого нет в контракте |
| `response.status.invalid` | статус не является HTTP-статусом (вне 100-599) |
| `response.status.mismatch` | статус корректен, но операция не объявляет для него ответа |
| `response.header.missing` | отсутствует `required`-заголовок ответа |
| `response.header.serialization` | значение заголовка ответа не разбирается |
| `response.header.schema` | значение заголовка ответа не удовлетворяет схеме |
| `response.header.unsupported` | Header Object использует `content` или style, отличный от `simple` |
| `response.body.missing` | ответ, объявивший схему, не прислал тела |
| `response.body.media_type` | media type ответа не объявлен |
| `response.body.decode` | тело-последовательность или multipart-тело ответа OpenAPI 3.2 не читается по элементам |
| `response.body.json` | JSON-тело ответа не парсится |
| `response.body.schema` | тело ответа не удовлетворяет схеме — по нарушению на каждый сбойный член, с `keyword` |
| `response.body.unsupported` | то же, что `request.body.unsupported`, на стороне ответа |
| `response.body.too_large` | тело ответа больше настроенного `messageBodyBytes`, поэтому не читалось |
| `response.body.non_seekable` | поток тела ответа нельзя перемотать |
| `response.body.unreadable` | поток тела ответа сообщает, что не закончился, и читает пусто |


Где заканчивается строгость — решение осознанное: пакет проверяет то, от чего
зависит вердикт по сообщению, и не проверяет то, что влияет только на
документацию. Отсутствующий `url` у сервера, схема безопасности без
обязательных для её типа полей, операция OpenAPI 3.0 без `responses` —
отвергаются, потому что без них валидация не состоится. С версии 3.1 поле
`responses` необязательно: операция без него не объявляет ни одного статуса,
поэтому её запросы проверяются, а любой ответ — `response.status.mismatch`.
`responses`, которое есть, но не называет ни одного ответа, отвергается в любой
версии. Response Object без обязательного по спеке
`description` или `encoding`, объявленный у media type, к которому спека его не
применяет, — принимаются, потому что вердикт от них не зависит. Для остального
есть линтер.

Три расхождения со спекой сделаны осознанно и зафиксированы:

| Где | Спека | Пакет |
|---|---|---|
| Percent-encoded разделитель внутри значения `pipeDelimited`/`spaceDelimited` | `\|` и пробел внутри значения MUST быть percent-encoded, поэтому `?ids=a%7Cb` — один элемент `a\|b` | складывает закодированную форму в разделитель и читает два элемента — ровно так же читает PHP-приложение, разбирающее тот же query, а согласие с приложением и есть смысл валидатора. Значение с разделителем внутри выразить нельзя |
| Header Object с `name` или `in` | оба MUST NOT be specified | игнорируются, а не отвергаются: имя заголовка в любом случае берётся из ключа карты |
| `example` и `examples` на одном объекте | взаимоисключающие | оба сохраняются как аннотации и отдаются потребителю; валидация не читает ни одно |

`deepObject` в этот список не входит: `f%5Ba%5D=1` и `f[a]=1` — один и тот же
параметр и здесь, и в собственном разборе query у PHP, а всё, что читается
сверх объекта из скаляров, спецификация оставляет неопределённым.

Пять ключевых слов принимаются и никогда не читаются ради вердикта, потому
что ни одно не меняет тот, который пакет может выдать: `allowEmptyValue`
(его смысл спецификацией не определён, а параметр с пустым значением
судится по своей схеме), `discriminator` (подсказка потребителю,
выбирающему ветвь `oneOf`; сами ветви всё равно вычисляются, а подсказка
решает только то, сбои какой ветви сообщаются — см. [Валидация
exchanges](#валидация-exchanges)), `xml`, `externalDocs` и `deprecated`. На
скомпилированной операции они сохраняются как написаны.

#### Форматы

`format` проверяется там, где у бэкенда есть проверка, и остаётся аннотацией
везде, кроме этого — значение с неизвестным или непроверяемым форматом за
него никогда не отвергается:

| Тип | Проверяется | Только аннотация |
|---|---|---|
| `string` | `date`, `time`, `date-time`, `duration`, `uri`, `uri-reference`, `uri-template`, `regex`, `ipv4`, `ipv6`, `uuid`, `email`, `hostname`, `idn-hostname`, `idn-email`, `iri`, `iri-reference`, `json-pointer`, `relative-json-pointer` | `byte`, `binary`, `password` и любое другое значение |
| `integer` | `int32` (−2³¹ … 2³¹−1), `int64` (−2⁶³ … 2⁶³−1; значение за пределами целого PHP приходит как float и судится по величине) | любое другое значение |
| `number` | — | `float`, `double` и любое другое значение |

## Политика совместимости

Что обещает номер версии начиная с 1.0.

| # | Предмет | Обещание |
|---|---|---|
| 1 | **Границы** | Публичный API — все типы с пометкой `@api`, кроме их членов с пометкой `@internal`. Всё, что `@internal`, может измениться в любом выпуске. |
| 2 | **Коды нарушений** | Код сохраняет имя и смысл в пределах мажорной версии. Новый код — минорный выпуск, поэтому у `match` по кодам нужен `default`. |
| 3 | **Вердикты** | Вердикт следует спецификациям OpenAPI и JSON Schema. Когда выпуск его исправляет, документ или сообщение, проходившие раньше, могут быть отвергнуты, и наоборот. Это патч или минор с записью в changelog. |
| 4 | **Диагностика** | Тексты сообщений, `expected` и `actual` нарушения и число нарушений на одну ошибку могут измениться в минорном выпуске. |
| 5 | **Конструкторы** | Конструкторы `@api`-классов растут только в конец, параметрами с умолчанием. Используйте именованные аргументы. |
| 6 | **Скомпилированные формы** | Массивы, которые отдают `Operation` и `Contract` (`CompiledParameter`, `CompiledRequestBody`, `CompiledResponses`, `CompiledSecurityScheme`), могут получить новые ключи в минорном выпуске. |
| 7 | **Версии OpenAPI** | Поддержка новой версии OpenAPI вместе с её вариантом в `SchemaDialect` — минорный выпуск. |
| 8 | **PHP** | Поддержка более новой PHP — патч. Отказ от версии PHP — мажорный выпуск. |

## Безопасность

**Объявленный `security` не проверяется.** Требования компилируются, и
требование, ссылающееся на необъявленную схему, роняет документ, — но запрос
без API-ключа проходит валидацию чисто. Пакет проверяет форму обмена по
контракту, а не авторизацию вызывающего: подстановка учётных данных — это
`rasuvaeff/property-testing-openapi`, а их проверка — middleware приложения.

Неподдерживаемая семантика контракта никогда не игнорируется: версии,
диалекты, ссылки, стили сериализации и schema assertions вне support matrix
отвергаются fail-closed, а объявленное ограничение, которое пакет не может
вычислить, сообщается, а не пропускается. То, что вычислить можно, —
вычисляется: незнакомая форма схемы передаётся бэкенду, а не выбрасывается,
потому что молча перестать проверять часть контракта — единственная ошибка,
которую валидатор допускать не вправе. Пользовательские документы и тела
сообщений читаются с byte- и JSON-depth-бюджетами; expected/actual в
диагностике рендерятся в ограниченной форме без раскрытия
credential-параметров и членов тела, чьё имя совпадает с
credential-паттерном.

Ключевое слово `pattern` — это регулярное выражение из документа, и backend
валидации исполняет его через `preg_match`. Контракт — доверенный вход (это
ваш документ, а не ваш трафик), но если вы компилируете чужие документы,
учтите: катастрофически бэктрекающий паттерн выбирает их автор. PHP-шный
`pcre.backtrack_limit` ограничивает каждый матч, и упёршийся в лимит матч
отваливается fail-closed, а не висит.

## Примеры

Runnable-скрипты — в [examples/](examples/README.md).

Компиляция схем кэшируется на экземпляр `Contract`: направленный rewrite,
JSON round trip и разбор бэкендом выполняются один раз на уникальную пару
«схема + направление + диалект», а не на каждое проверенное сообщение.
Контракт предъявляет одни и те же несколько схем на каждый запрос, поэтому
цена принадлежит именно сюда — разницу меряет `composer bench`.

## Разработка

```bash
make install
make build
make release-check
```

Тесты используют property-based проверки законов и round-trip'ов
сериализации, а differential-корпус закрепляет согласие вердиктов с
`league/openapi-psr7-validator`. Второй закоммиченный корпус прогоняет те же
многофайловые деревья документов через `cebe/php-openapi` (dev-only oracle
для OAS 3.0) и закрепляет осознанные дивергенции: наш бюджет глубины
отвергает длинные цепочки, которые oracle инлайнит, а cross-file цикл,
подвешивающий oracle, у нас — быстрая стабильная ошибка. Решение по backend
и статус executable corpus записаны в [FEASIBILITY.md](FEASIBILITY.md).

## Лицензия

BSD-3-Clause. См. [LICENSE.md](LICENSE.md).
