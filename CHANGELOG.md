# Changelog

All notable changes to `kubernetes-api-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.0.1 - 2026-12-16

### Fixed

- `IntegrationGuard` accepts a bracketed IPv6 loopback apiserver (`https://[::1]:6443`).
- A namespace scope can no longer be bypassed by call order: binding a resource that already
  lists across all namespaces, or whose namespaced kind was made cluster-wide, to a scoped cluster
  throws `NamespaceScopeException` (it listed every namespace before).
- Path segments, resource names and Status reasons are anchored with `\z`: a trailing newline
  (`"prod\n"`) no longer passes validation or reaches an exception message.
- An empty merge, strategic-merge or apply patch is sent as `{}`, not the JSON array `[]`.
- Exec output is bounded in total (256 MiB across stdout, stderr and the status; `new
  ExecStreamParser(limit:)`): past it `WebSocketException::outputTooLarge` is thrown instead of
  memory running out.
- `exec()` honours `client.options.connect_timeout` for opening its socket (TCP and TLS); it waited
  up to 30 seconds whatever was set. `exec()` still connects directly, without `client.options.proxy`.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

### Fixed

- With Guzzle 8.3 or later, a quiet watch or log follow no longer ends after `client.options.timeout`
  seconds of silence. Guzzle 8.3 decodes streamed bodies itself, so the stream's idle timeout
  (`client.stream_timeout`, none by default) now applies from the start; with none set, waiting for
  the response headers is bounded by PHP's `default_socket_timeout`.

## 1.2.2 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, enums `^1.1.0`,
  http-client-rate-limits `^1.1.0`; dev: testing `^1.2.1`.

## 1.2.1 - 2026-10-10

### Changed

- A YAML syntax error in a kubeconfig now throws `KubeConfigException` (the documented type,
  `Kubeconfig at <path> is not valid YAML (line N).`) instead of Symfony's `ParseException`; both
  extend `RuntimeException`. Code that caught `ParseException` while loading a kubeconfig
  (`Kubernetes::fromKubeConfig()` or a cluster with the `kubeconfig` source) should catch
  `KubeConfigException`.

### Security

- A wrong-typed cluster `token` (`kubernetes.clusters.<name>.token` set to a number, an array or
  an object) no longer shows in the `ClusterConfigurationException` message: it is read through
  package-toolkit's secret reader (now `^1.3`) and named by its type only (`[int] given.`). The
  cluster definition and every cluster setting value are now `#[SensitiveParameter]`, so no stack
  frame carries the token when a cluster fails to resolve, whichever setting is at fault.
- A malformed kubeconfig no longer puts its credentials into a stack trace. Every
  `KubeConfigLoader` parameter carrying part of the kubeconfig (a user entry with its `token`,
  `client-key-data`, password, `exec` env or `auth-provider` config; a cluster entry with its
  `proxy-url`), and the decoded PEM written to a temp file, is now `#[SensitiveParameter]`. A YAML
  syntax error no longer surfaces Symfony's `ParseException`, whose message quoted the offending
  line and whose frames carried the whole file (see Changed). Which kubeconfigs load is unchanged.

## 1.2.0 - 2026-10-10

### Added

- `Cluster::withRedirects()`, `withoutRedirects()` and `followsRedirects()`, plus the
  `clusters.*.follow_redirects` config key (`KUBERNETES_FOLLOW_REDIRECTS`, default off, read
  strictly): opt one cluster in to following HTTP redirects, with Guzzle's defaults. The
  opt-in is transport policy, so `applyConfig()` keeps it. An explicit
  `client.options.allow_redirects` is honoured as the global form for clusters that do not opt
  in.
- `KubernetesException::status()`, `reason()`, `apiMessage()` and `details()`: the HTTP status
  and the apiserver Status fields, read from the body on demand.
- `Cluster::withRedactedErrors()` and `redactsErrors()`, plus the `clusters.*.redact_errors`
  config key (`KUBERNETES_REDACT_ERRORS`, default off, read strictly): `KubernetesException`
  messages carry status and reason only (`HTTP 409 AlreadyExists`), not even the Status
  `message`. `apiMessage()`, `details()` and `$e->response` still read the body.
- `ServiceAccount::requestToken($expirationSeconds, $audiences, $boundTo)`: mint a short-lived
  service-account token through the TokenRequest API, as `kubectl create token` does. Only the
  fields given are sent. It returns a `ServiceAccountToken`: `token`, `expiresAt` (UTC),
  `audiences`, `boundObjectRef` and `isExpired()`; `var_dump()`, `print_r()` and `dump()` mask
  the token. Input the apiserver would refuse throws `InvalidResourceException` before any
  request: under 600 seconds, an unnamed service account, a dry run, or a binding to anything
  but an existing Pod, Secret or Node. Failures are always body-free (`HTTP 403 Forbidden`),
  whatever the cluster's redaction, and an answer without a token throws
  `KubernetesException::malformedResponse()`.
- `Kubernetes::fake()` answers TokenRequests: a deterministic `fake-token-{namespace}.{name}.{n}`
  for a seeded service account, and a 404 for any other. New assertions:
  `assertTokenRequested($serviceAccount, $namespace, $expirationSeconds)` and
  `assertNoTokenRequested()`. A token request is a create on the `token` subresource, so
  `assertCreated('serviceAccounts')` sees it too.

### Changed

- A redirect (3xx) the client did not follow now throws `KubernetesException`, naming the
  status and the target's origin only (no path, query or body), and `ping()` reports false.
  Behaviour change: it used to read as an empty success.
- A `KubernetesException` whose body has no Status `message` now reads
  `Kubernetes API request failed: HTTP 502` (plus the Status `reason`, when there is one).
  Behaviour change: it used to be Laravel's `HTTP request returned status code 502:` followed by
  a summary of the raw body. Code that read a non-Status body from `getMessage()` must read
  `$e->response->body()`. Messages that carry the apiserver's Status `message` are unchanged.
- A refused exec upgrade (`WebSocketException`) now names the status line, plus the apiserver's
  Status `message` when one arrived with it. It used to carry the raw response headers and body.

### Security

- HTTP redirects are no longer followed by default, on every apiserver request, streams
  included. A followed redirect replayed the bearer token on a same-origin hop, presented the
  client certificate to the new host, replayed a write's body (a Secret's data) on a 307 or 308,
  and had the target's answer parsed as the apiserver's. The apiserver never redirects an API
  call. Behaviour change: a cluster URL that redirects (e.g. `http://` to `https://`) now fails
  with a clear error. Fix the URL, or opt in.
- Exception messages no longer carry the raw response body. Laravel's request exception embedded
  a 120-character body summary, and its handler wrote that summary into the message on report
  (replacing even the Status message), so an edge HTML page or a proxy that echoes the
  `Authorization` header put the bearer token into logs and `failed_jobs`. A refused exec
  upgrade had the same problem.

## 1.1.1 - 2026-10-10

### Fixed

- `ConfigMap::getData('0')` and `Secret::getData('0')` now return the `"0"` entry. They returned
  the whole map, because `'0'` was read as "no key". Only a null (or omitted) key returns the
  whole map.
- `metadata.labels` / `annotations` inside a pod template (`setTemplate()` on Deployment,
  StatefulSet, DaemonSet, ReplicaSet, ReplicationController and Job) and inside a CronJob's
  `setJobTemplate()` (plus its pod template) now always encode as JSON objects. Numeric-string
  keys (`"0"`) turned them into a JSON list there, and the apiserver answered 400; 1.1.0 fixed
  this for top-level maps only.

## 1.1.0 - 2026-10-09

### Added

- `Cluster::withTokenFile()` / `getTokenFile()` and `KubeConfig::$tokenFile`: a bearer-token
  file read again for every request, so a rotated token is picked up. `withToken()` replaces
  a token file.
- Kubeconfig users with a `tokenFile` (relative to the kubeconfig's directory, like the
  certificate paths). The file is read again for every request.
- `Container::setImage($image, null)` sets an image without a tag.
- `Volume::fromSecret()` / `fromConfigMap()` take an optional volume name as their second
  argument.
- `KubeConfig::$namespace`: the kubeconfig context's namespace.

### Changed

- A kubeconfig context's `namespace` is now used: `Kubernetes::fromKubeConfig()` /
  `connect()` take it as the cluster's default namespace, and so does a `kubeconfig`-source
  cluster that sets no `namespace` of its own. Behaviour change: the shipped
  `clusters.default.namespace` no longer defaults to `'default'` (it is
  `env('KUBERNETES_NAMESPACE')`), so the order is the cluster's `namespace`, then the
  context's, then `default`. A published config still carrying `'default'` keeps the old
  behaviour.
- Documentation: the README hero image uses an absolute URL, so it renders on Packagist and other
  sites.
- Maintenance: `composer.json` `homepage` and `support.docs` link to the package documentation.

### Removed

- `PersistentVolume::setSelectors()`, `addSelector()` and `getSelectors()`. A PersistentVolume
  has no `spec.selector` (the claim has one), so they only wrote a field the apiserver drops
  (or refuses under strict field validation). Removing public methods is breaking; it ships in
  this minor release because the methods never produced a valid request. To upgrade, drop the
  calls: a selector belongs on the claim (`PersistentVolumeClaim::setSelectors()` /
  `addSelector()`).

### Fixed

- `Volume::emptyDirectory()` without options now sends `emptyDir: {}`. It used to send the
  string `"{}"`, which the apiserver rejected (400) for every pod built that way.
- `PersistentVolume::setSource()` / `getSource()` now use the inline volume-source fields
  (`spec.nfs`, `spec.csi`, …) the apiserver expects. They used to read and write a
  non-existent `spec.source.<type>`, so no PersistentVolume built with `setSource()` was
  valid and `getSource()` never read a real one. `setSource()` now replaces any other source,
  and `getSource()` without a name returns the source keyed by its type (`['csi' => [...]]`).
- The dynamic `getX()` / `setX()` / `withX()` / `addToX()` / `removeX()` accessors now strip
  only the leading verb. `getTargetPort()` used to read `tarPort` and `setSubsets()` wrote
  `subs`, because every occurrence of the verb in the name was removed.
- `RoleBinding::addSubject()` / `ClusterRoleBinding::addSubject()` no longer give a
  `ServiceAccount` subject the rbac `apiGroup` when no namespace is passed (the apiserver
  answered 422). Behaviour change: `ClusterRoleBinding::addSubject('ServiceAccount', …)`
  without a namespace now throws `InvalidResourceException`, since a cluster-scoped binding
  cannot default it.
- `TraefikService::to()` now accepts `int|string` and sends a numeric port (`80` or `'80'`)
  as an integer. A quoted `"80"` was read by Traefik as a port name, which no service has,
  so the route never served. Named ports (`'http'`) are unchanged.
- `TraefikRoute::hostRule()` and `pathRule()` now validate their input and throw
  `InvalidResourceException` for anything that is not an RFC 1123 hostname, or a path
  starting with `/` free of backticks and whitespace. A value such as
  ``a.test`) || Host(`victim.test`` used to inject extra matchers into the rule. Raw rules
  still go through `matchRule()`.
- The label selector builders (`whereLabel()`, `whereLabelNot()`, `whereLabelIn()`,
  `whereLabelNotIn()`, `whereLabelExists()`, `whereLabelMissing()`) now validate keys and
  values against the Kubernetes label grammar and throw `InvalidResourceException` before
  any request. `whereLabelIn('tenant', ['acme,globex'])` used to widen a tenant filter to
  both tenants.
- In-cluster clusters (`source: in-cluster`, `Kubernetes::inCluster()`) now re-read the
  service-account token file for every HTTP request and exec. The token used to be read
  once and kept for the life of the process, so long-running workers got 401s after the
  kubelet rotated it.
- Kubeconfig users that authenticate with an `exec` plugin, an `auth-provider` or a
  username/password now throw `KubeConfigException` naming the user and the method. They used
  to load with no credentials, so every request went out anonymous (401/403) with no hint why.
- `lazy()` and `each()` no longer leave the last `continue` token on the builder. A second
  `lazy()` or a `get()` on the same builder used to return only the last page.
- Resources returned by `get()`, `lazy()`, `find()`, `create()`, `update()`, `patch()`,
  `delete()` and `watch()` now keep a generic `Resource`'s runtime kind, apiVersion,
  `setPlural()` and `usingNamespaces()`. A listed generic resource (list items carry no
  kind/apiVersion) could not be written back, and a namespaced one wrote to the
  cluster-scoped path.
- ConfigMap `data` / `binaryData`, Secret `data` / `stringData` and `metadata.labels` /
  `annotations` now always encode as JSON objects. Keys that are numeric strings (`"0"`,
  `"1"`) used to turn the map into a JSON list, whether it was decoded from the apiserver or set
  with `setData(['0' => …])`, and the apiserver answered 400.
- `ConfigMap::setData([])` and `Secret::setData([])` now remove `data`, and `setLabels([])` /
  `setAnnotations([])` (and removing the last label or annotation) send `{}`. All four used to
  send the JSON list `[]`, which the apiserver answered with a 400.
- `toArray()`, `toJson()` and `dump()` no longer write `kind` / `apiVersion` into the resource,
  so serialising a listed item no longer makes `isDirty()` report true. The output still
  carries both.
- `getName()` now returns `?string` (null for an unnamed resource) instead of throwing a
  `TypeError`. `Volume::fromSecret()` / `fromConfigMap()`, `Job::podsSelectors()` and
  `Service::getClusterDns()` throw `InvalidResourceException` for an unnamed resource instead.
- `Container::setImage()` no longer appends `:latest` (or the given tag) to a reference that
  already carries a tag or a digest. `nginx:1.27` became `nginx:1.27:latest` and a
  digest-pinned image became invalid, which the kubelet failed with `InvalidImageName`.
- The volume names `Volume::fromSecret()` / `fromConfigMap()` derive are now valid DNS-1123
  labels: dots become hyphens and a name is cut to 63 characters. `app.example.com` gave
  `app.example.com-secret-volume`, which the apiserver answered with a 422.
- Without an explicit path the kubeconfig loader now merges every file in `KUBECONFIG`, like
  kubectl: missing files are skipped and the first file to set a value wins. Only the first
  path used to be read, and a missing first file failed the load.
- `Kubernetes::fake()`: `update()`, `updateOrCreate()` and `patch()` now keep the stored
  `status`, as the apiserver does on the main resource. The fake used to replace it with
  whatever was sent, so a freshly built manifest wiped a seeded status.
- `Kubernetes::fake()` now creates objects that carry `metadata.generateName` instead of
  answering 422, generating `<generateName><5 random characters>` like the apiserver.
- `Kubernetes::fake()` now reads `limit(0)` as no limit, like the apiserver. It used to
  page one item at a time.
- `Kubernetes::fake()->seed()` now puts a namespaced item without `metadata.namespace` in the
  target cluster's default namespace, where `create()` through that cluster would put it. It
  always used `default`, so a seed into a cluster with another default namespace was never
  listed. The target cluster is resolved, so seeding into an unknown cluster name now throws
  `ClusterNotFoundException`.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- A fluent, Eloquent-style Kubernetes API client behind the `Kubernetes` facade, built on
  Laravel's HTTP client. The facade root is the injectable `KubernetesManager`; the facade is
  `final` and documents every method.
- Named clusters from config (`default` + `clusters`, each with a `url`, `kubeconfig` or
  `in-cluster` source, a default `namespace` and a `manager` name) or registered in code with
  `Kubernetes::registerCluster()`; `Kubernetes::cluster()`, `hasCluster()` and `clusters()`.
- Ad-hoc clusters with `Kubernetes::url()`, `connect(KubeConfig)`, `fromKubeConfig()` and
  `inCluster()`. Clusters (`RoundlyConsulting\KubernetesApi\Cluster`) are immutable: every
  `url()` / `with*()` / `without*()` returns a new instance.
- `Kubernetes::namespace('shop')` — a namespace scope that pins every resource it hands out and
  throws `NamespaceScopeException` on any attempt to leave it.
- `Kubernetes::ping()` and `Kubernetes::version()` (a `VersionInfo` DTO), on any cluster too.
- `Kubernetes::fake()` — an in-memory apiserver for tests (`seed`, `seedLogs`, `stubExec`,
  `stubVersion`, `unreachable`) that records every request, with `assertCreated/Updated/Patched/
  Scaled/Restarted/Deleted/Executed/Sent` and an `assertNothing*` for each.
- A raw `Cluster::request()` escape hatch that is authenticated, rate limited and faked like the
  typed resources.
- First-class resources for the core API — pods, deployments, services, secrets, jobs, ingresses,
  RBAC, storage and more — plus Traefik routes, middlewares, TLS and transport CRDs.
- Your own custom resources (CRDs), registered in config or with `Kubernetes::registerResource()`.
- Create, find, update, `updateOrCreate()` (conflict-safe) and delete, with label and field
  selectors and paginated lists.
- `patch()`, `scale()`, `rolloutRestart()`, `dryRun()` and long-lived `watch()` streams.
- Pod `logs()` and `exec()`.
- Typed value objects (`Container`, `Port`, `Probe`, `Volume`, `VolumeMount`) for building
  resources, and a TLS helper for `kubernetes.io/tls` secrets.
- Per-cluster client-side rate limiting that honours the apiserver's `Retry-After`, with an
  optional fail-fast `max_wait`.
- `php artisan kubernetes:ping` to check connectivity to a cluster (the default one when no
  name is given).
- Typed accessors for all 33 packaged resources on the facade and on every cluster (previously
  17 of them were untyped macros).

### Changed

- The client class `RoundlyConsulting\KubernetesApi\Kubernetes` is split into the
  `KubernetesManager` facade root and the immutable `Cluster` client.
- `setManagerName()` is now `withManagerName()` and returns a copy.
- `registerCluster()` closures must return the configured `Cluster`; the generated
  `Kubernetes::get<Name>Cluster()` accessors are gone (use `Kubernetes::cluster('<name>')`).
- The Namespace resource class is `Resources\KubernetesNamespace` (was `Resources\Namespaces`);
  the accessor is still `namespaces()`.
- An unknown cluster throws `ClusterNotFoundException` (was `BadMethodCallException`); a resource
  used without a cluster throws `ClusterConfigurationException`.
- Rate limiting builds its limiter through the `RateLimits` facade of
  http-client-rate-limits-for-laravel.

### Removed

- The misspelled aliases `getPlurarKind()` and `Job::getSuccededPodsCount()` (use
  `getPluralKind()` and `getSucceededPodsCount()`).

### Fixed

- `Kubernetes::url(...)->withToken(...)` mutated the facade's shared instance, so a token or URL
  set by one caller leaked into every later `Kubernetes::…()` call.
- A typo in `KUBERNETES_VERIFY_SSL` turned TLS verification off, `KUBERNETES_RATELIMIT_ENABLED=off`
  kept throttling on, and `KUBERNETES_RATELIMIT_ADAPTIVE=1` left adaptive off. All three switches
  now take the usual env spellings and throw on anything else.
- A kubeconfig's `insecure-skip-tls-verify` was cast with `(bool)`, so a quoted `"false"` skipped
  TLS verification. It is read as a boolean now and anything else throws `KubeConfigException`.
- Junk config fell back silently: `(int)` turned `KUBERNETES_RATELIMIT=five` into a broken budget,
  a junk `max_wait` / `jitter` was dropped, a `timespan` typo became a minute, a non-numeric
  `client.options.timeout` was dropped from streams (and an env-string timeout was refused by
  Guzzle), and non-string cluster settings, `default`, `traefik.group` or a non-array `clusters` /
  `resources` map quietly used defaults. Every key is read strictly now and throws naming it; a
  key that is not set keeps its default.
- Blank means not set: a blank value (a host's `KEY=`, empty or whitespace only) reads exactly
  like an absent key and takes its default. `KUBERNETES_TOKEN=` sends no token,
  `KUBERNETES_SOURCE=` is `url`, `KUBERNETES_NAMESPACE=` is `default`, `KUBERNETES_CLUSTER=` is the
  `default` cluster, a blank `KUBERNETES_STREAM_TIMEOUT` is the default 0, and a blank
  `max_wait` / `jitter` is unset (a blank `max_wait` used to become a 0 ms fail-fast ceiling).
- A `resources` entry that is not a `Resource` subclass failed with an undefined-method error;
  it throws `InvalidResourceException`.
