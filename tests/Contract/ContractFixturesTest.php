<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RoundlyConsulting\KubernetesApi\Cluster;
use RoundlyConsulting\KubernetesApi\Concerns\InteractsWithRateLimits;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\KubeConfig;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\KubernetesPatch;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\PodLogOptions;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\Scale;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\ServiceAccountToken;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\VersionInfo;
use RoundlyConsulting\KubernetesApi\DataTransferObjects\WatchEvent;
use RoundlyConsulting\KubernetesApi\Enums\PatchType;
use RoundlyConsulting\KubernetesApi\Exceptions\ClusterConfigurationException;
use RoundlyConsulting\KubernetesApi\Exceptions\ClusterNotFoundException;
use RoundlyConsulting\KubernetesApi\Exceptions\InvalidResourceException;
use RoundlyConsulting\KubernetesApi\Exceptions\KubeConfigException;
use RoundlyConsulting\KubernetesApi\Exceptions\KubernetesException;
use RoundlyConsulting\KubernetesApi\Exceptions\RateLimitExceededException;
use RoundlyConsulting\KubernetesApi\Facades\Kubernetes;
use RoundlyConsulting\KubernetesApi\Http\HttpTransport;
use RoundlyConsulting\KubernetesApi\Resources;
use RoundlyConsulting\KubernetesApi\Resources\Resource;
use RoundlyConsulting\KubernetesApi\Resources\Types\Container;
use RoundlyConsulting\KubernetesApi\Resources\Types\ContainerStatus;
use RoundlyConsulting\KubernetesApi\Resources\Types\EmptyObject;
use RoundlyConsulting\KubernetesApi\Resources\Types\PersistentVolumeClaimTemplate;
use RoundlyConsulting\KubernetesApi\Resources\Types\Port;
use RoundlyConsulting\KubernetesApi\Resources\Types\Probe;
use RoundlyConsulting\KubernetesApi\Resources\Types\TraefikRoute;
use RoundlyConsulting\KubernetesApi\Resources\Types\TraefikService;
use RoundlyConsulting\KubernetesApi\Resources\Types\Type;
use RoundlyConsulting\KubernetesApi\Resources\Types\Volume;
use RoundlyConsulting\KubernetesApi\Resources\Types\VolumeMount;
use RoundlyConsulting\KubernetesApi\Support\InClusterConfigLoader;
use RoundlyConsulting\KubernetesApi\Support\JsonPayload;
use RoundlyConsulting\KubernetesApi\Support\KubeConfigLoader;
use RoundlyConsulting\KubernetesApi\Support\PathSegment;
use RoundlyConsulting\KubernetesApi\Testing\ApiPath;
use RoundlyConsulting\KubernetesApi\WebSocket\ExecStreamParser;
use RoundlyConsulting\KubernetesApi\WebSocket\WebSocketFrame;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/*
 * The contract fixtures the Rust twin (kubernetes-api-for-rust-laravel) copies byte-identical:
 * what goes on the wire for every operation (method, path, query string, headers, body bytes),
 * the JSON every builder produces, how answers are parsed (lists, scale, version, token
 * requests, watch lines, exec status, WebSocket frames, the typed getters), every exception
 * message, the path / selector / naming rules, how kubeconfig files resolve, and the YAML a
 * kubeconfig may use. Run with
 * KUBERNETES_WRITE_CONTRACT=1 to rewrite them.
 */

final class ContractApplication extends Resource
{
    protected string $kind = 'Application';

    protected string $version = 'example.com/v1';

    protected bool $usesNamespaces = true;
}

final class ContractQueue
{
    /** @var list<array{0: int, 1: string, 2?: array<string, string>}> */
    public static array $responses = [];
}

function kubernetesContract(string $name, mixed $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;
    $json = json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";

    if (getenv('KUBERNETES_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $json);
    }

    expect($json)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

function contractCluster(string $url = 'https://k8s.test:6443', ?string $manager = 'roundly'): Cluster
{
    return Cluster::make()
        ->url($url)
        ->withToken('test-token')
        ->withManagerName($manager)
        ->withDefaultNamespace('apps');
}

/**
 * Run an operation against a faked apiserver answering from `$responses` in order (then
 * `200 {}`), and return what went on the wire.
 *
 * @param  list<array{0: int, 1: string, 2?: array<string, string>}>  $responses
 * @return list<array<string, mixed>>
 */
function contractRecord(Closure $operation, array $responses = []): array
{
    ContractQueue::$responses = $responses;
    $before = count(Http::recorded());

    try {
        $operation();
    } catch (Throwable $e) {
        // The wire is what counts; a failure the case expects is fine.
    }

    return array_map(static function (array $pair): array {
        /** @var Request $request */
        $request = $pair[0];

        return [
            'method' => $request->method(),
            'url' => $request->url(),
            'headers' => array_filter([
                'content-type' => $request->header('Content-Type')[0] ?? null,
                'accept-encoding' => $request->header('Accept-Encoding')[0] ?? null,
                'user-agent' => str_starts_with($request->header('User-Agent')[0] ?? '', 'GuzzleHttp') ? null : ($request->header('User-Agent')[0] ?? null),
                'authorization' => $request->header('Authorization')[0] ?? null,
            ], static fn (?string $value): bool => $value !== null),
            'body' => $request->body(),
        ];
    }, array_slice(Http::recorded()->all(), $before));
}

function contractError(Closure $operation): string
{
    try {
        $operation();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return '(no error)';
}

function contractResponse(int $status, string $body, array $headers = ['Content-Type' => 'application/json']): ClientResponse
{
    return new ClientResponse(new Response($status, $headers, $body));
}

beforeEach(function (): void {
    Date::setTestNow(Carbon::parse('2026-01-02T03:04:05+00:00'));

    Http::fake(static function (): mixed {
        $next = array_shift(ContractQueue::$responses) ?? [200, '{}'];

        return Http::response($next[1], $next[0], $next[2] ?? ['Content-Type' => 'application/json']);
    });
});

afterEach(function (): void {
    Date::setTestNow();
});

it('pins what goes on the wire', function (): void {
    $cluster = contractCluster();
    $found = [200, (string) json_encode(['metadata' => ['name' => 'web', 'resourceVersion' => '42']])];
    $missing = [404, (string) json_encode(['kind' => 'Status', 'reason' => 'NotFound', 'message' => 'not found', 'code' => 404])];
    $token = [201, (string) json_encode(['status' => ['token' => 'minted', 'expirationTimestamp' => '2026-01-02T04:04:05Z']])];

    $cases = [
        'list_selectors' => fn () => $cluster->pods()
            ->whereLabel('app', 'web')
            ->whereLabelNot('tier', 'db')
            ->whereLabelIn('env', ['prod', 'stage'])
            ->whereLabelNotIn('zone', ['a'])
            ->whereLabelExists('example.com/owner')
            ->whereLabelMissing('canary')
            ->whereField('status.phase', 'Running')
            ->whereFieldNot('spec.nodeName', 'node-1')
            ->limit(5)
            ->continueFrom('token-1')
            ->get(),
        'list_all_namespaces' => fn () => $cluster->deployments()->allNamespaces()->get(),
        'list_cluster_scoped' => fn () => $cluster->nodes()->get(['pretty' => 0]),
        'list_custom_query' => fn () => $cluster->configMaps()->get(['resourceVersion' => '0', 'pretty' => true, 'x' => 'a b&c#d+e/f']),
        'find' => fn () => $cluster->pods()->setName('web-0')->find(),
        'find_rbac_name' => fn () => $cluster->clusterRoles()->setName('system:controller:job@x+y')->find(),
        'find_namespace_resource' => fn () => $cluster->namespaces()->setName('prod')->find(),
        'find_scoped' => fn () => $cluster->namespace('prod')->secrets()->setName('db')->find(),
        'create' => fn () => $cluster->configMaps()->setName('cfg')->setLabels(['app' => 'web'])->setData(['app.env' => 'A=1', 'note' => 'héllo/日本 😀'])->create(),
        'create_dry_run' => fn () => $cluster->secrets()->setName('creds')->setData(['password' => 's3cret'])->dryRun()->create(),
        'create_generate_name' => fn () => $cluster->jobs()->setAttribute('metadata.generateName', 'job-')->create(),
        'create_without_manager' => fn () => contractCluster(manager: null)->services()->setName('web')->create(),
        'update' => fn () => $cluster->deployments()->setName('web')->setReplicas(3)->update(),
        'update_or_create_found' => fn () => $cluster->deployments()->setName('web')->setReplicas(2)->updateOrCreate(),
        'update_or_create_missing' => fn () => $cluster->deployments()->setName('web')->setReplicas(2)->updateOrCreate(),
        'patch_strategic' => fn () => $cluster->deployments()->setName('web')->patch(KubernetesPatch::strategicMerge(['spec' => ['replicas' => 2]])),
        'patch_merge' => fn () => $cluster->configMaps()->setName('cfg')->patch(KubernetesPatch::merge(['data' => ['note' => 'héllo/日本'], 'metadata' => ['labels' => ['gone' => null]]])),
        'patch_json' => fn () => $cluster->deployments()->setName('web')->patch(KubernetesPatch::json([['op' => 'replace', 'path' => '/spec/replicas', 'value' => 4]])),
        'patch_apply' => fn () => $cluster->deployments()->setName('web')->dryRun()->patch(KubernetesPatch::apply(['apiVersion' => 'apps/v1', 'kind' => 'Deployment', 'metadata' => ['name' => 'web']], force: true)),
        'patch_apply_fallback_manager' => fn () => contractCluster(manager: null)->deployments()->setName('web')->patch(KubernetesPatch::apply(['spec' => ['replicas' => 1]])),
        'patch_merge_ignores_force' => fn () => $cluster->deployments()->setName('web')->patch(new KubernetesPatch(PatchType::Merge, ['spec' => []], force: true)),
        'delete_default' => fn () => $cluster->pods()->setName('web-0')->delete(),
        'delete_options' => fn () => $cluster->pods()->setName('web-0')->dryRun()->delete(['gracePeriodSeconds' => 0], Type::make()->setPropagationPolicy('Background')->setAttribute('gracePeriodSeconds', 0)),
        'scale' => fn () => $cluster->deployments()->setName('web')->scale(4),
        'rollout_restart' => fn () => $cluster->statefulSets()->setName('db')->rolloutRestart(),
        'logs' => fn () => $cluster->pods()->setName('web-0')->logs(new PodLogOptions(container: 'app', follow: false, tailLines: 10, sinceSeconds: 60, timestamps: true, previous: true, limitBytes: 1024)),
        'logs_default' => fn () => $cluster->pods()->setName('web-0')->logs(),
        'stream_logs' => fn () => iterator_to_array($cluster->pods()->setName('web-0')->streamLogs()),
        'watch' => fn () => $cluster->pods()->whereLabel('app', 'web')->watch(static fn (): null => null, ['resourceVersion' => '10', 'timeoutSeconds' => 30]),
        'watch_all_namespaces' => fn () => $cluster->events()->allNamespaces()->watch(static fn (): null => null),
        'token_request' => fn () => $cluster->serviceAccounts()->setName('ci')->requestToken(900, ['vault', 'https://k8s.test'], Resources\Pod::make(['metadata' => ['name' => 'web-0', 'uid' => 'uid-1']])),
        'token_request_minimal' => fn () => $cluster->serviceAccounts()->setName('ci')->requestToken(),
        'version' => fn () => $cluster->version(),
        'traefik_override' => function () use ($cluster): void {
            config()->set('kubernetes.traefik.group', 'traefik.containo.us/v1alpha1');
            $cluster->traefikMiddlewares()->setName('https')->find();
            config()->set('kubernetes.traefik.group', 'traefik.io/v1alpha1');
        },
        'traefik_list' => fn () => $cluster->traefikIngressRoutes()->get(),
        'custom_resource' => fn () => $cluster->resource(ContractApplication::class)->setName('shop')->find(),
        'path_prefix' => fn () => contractCluster('https://rancher.test/k8s/clusters/c-1/')->pods()->setName('web-0')->find(),
        'no_token' => fn () => Cluster::make()->url('http://127.0.0.1:8001')->pods()->get(),
    ];

    $responses = [
        'update_or_create_found' => [$found],
        'update_or_create_missing' => [$missing],
        'token_request' => [$token],
        'token_request_minimal' => [$token],
        'logs' => [[200, "a\nb\n", ['Content-Type' => 'text/plain']]],
        'stream_logs' => [[200, "a\nb\n", ['Content-Type' => 'text/plain']]],
        'version' => [[200, '{"major":"1","minor":"34","gitVersion":"v1.34.0"}']],
    ];

    $recorded = [];

    foreach ($cases as $case => $operation) {
        $recorded[$case] = contractRecord($operation, $responses[$case] ?? []);
    }

    $recorded['exec_path'] = $cluster->pods()->setName('web-0')->getExecPath(['sh', '-c', 'echo a&b c'], 'app', true);
    $recorded['exec_path_default'] = $cluster->pods()->setName('web-0')->getExecPath(['ls']);

    kubernetesContract('requests.json', $recorded);
});

it('pins the manifests the builders produce', function (): void {
    $pretty = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;

    $container = Container::make()
        ->setName('app')
        ->setImage('nginx', '1.27')
        ->addPort(80, 'TCP', 'http')
        ->addPort(9090)
        ->addToEnvironment('PLAIN', 'value')
        ->addToEnvironment('NULL', null)
        ->addToEnvironmentFromSecret('DB_PASSWORD', 'db', 'password')
        ->addToEnvironmentFromSecret('TOKEN', 'token')
        ->addToEnvironmentFromConfigMap('MODE', 'cfg', 'mode')
        ->addToEnvironmentFromFieldReference('POD_IP', 'status.podIP')
        ->setMinimumMemory(1)
        ->setMinimumCpu('250m')
        ->setMaximumMemory(512, 'Mi')
        ->setMaximumCpu('1')
        ->setReadinessProbe(Probe::http('/ready', 8080, ['X-Probe' => 'yes'], 'HTTPS'))
        ->setLivenessProbe(Probe::tcp(80, 'localhost'))
        ->setStartupProbe(Probe::make()->command(['cat', '/tmp/ok']))
        ->addVolumeMount(VolumeMount::make()->setName('data')->mountTo('/data', 'sub'))
        ->addVolumeMounts([VolumeMount::make()->setName('cfg')->mountTo('/etc/cfg')]);

    $secret = Resources\Secret::make()->setName('tls.example.com');
    $config = Resources\ConfigMap::make()->setName(str_repeat('very-long-config-map-name.', 4).'end');

    $pod = Resources\Pod::make()
        ->setName('web-0')
        ->setNamespace('apps')
        ->setLabels(['app' => 'web', '0' => 'zero'])
        ->setAnnotations(['note' => 'héllo'])
        ->setContainers([$container])
        ->setInitContainers([Container::make()->setName('init')->setImage('busybox@sha256:abc')->setEnvironment(['A' => 1, 'B' => null, ['name' => 'C', 'value' => 'c']])])
        ->addImagePullSecrets(['regcred', 'other'])
        ->addVolume(Volume::make()->emptyDirectory('data'))
        ->addVolumes([
            Volume::make()->emptyDirectory('cache', ['medium' => 'Memory']),
            Volume::make()->fromSecret($secret),
            Volume::make()->fromConfigMap($config),
            Volume::make()->fromSecret($secret, 'explicit'),
        ]);

    $template = Resources\Pod::make()->setLabels(['app' => 'web'])->setContainers([Container::make()->setName('app')->setImage('nginx', null)]);

    $manifests = [
        'pod' => $pod,
        'pod_empty_maps' => Resources\Pod::make()->setName('p')->setLabels([])->setAnnotations(['a' => 'b'])->removeAnnotation('a'),
        'deployment' => Resources\Deployment::make()->setName('web')->setNamespace('apps')->setReplicas(3)->setPodsSelectors(['app' => 'web'])->setTemplate($template)->setUpdateStrategy('RollingUpdate', '1', '50%')->setMinReadySeconds(10),
        'deployment_recreate' => Resources\Deployment::make()->setName('web')->setUpdateStrategy('Recreate')->setPodsSelectors([]),
        'daemon_set' => Resources\DaemonSet::make()->setName('agent')->setUpdateStrategy('RollingUpdate', '2')->setPodsSelectors(['app' => 'agent'])->setTemplate($template),
        'stateful_set' => Resources\StatefulSet::make()->setName('db')->setServiceName('db')->setReplicas(2)->setVolumeClaimTemplates([
            PersistentVolumeClaimTemplate::make()->setName('data')->setAccessModes(['ReadWriteOnce'])->setStorageClassName('fast')->setStorageRequest('10Gi'),
        ]),
        'replica_set' => Resources\ReplicaSet::make()->setName('web-1')->setPodsSelectors(['app' => 'web'])->setSelectors(['ignored' => 'no']),
        'replication_controller' => Resources\ReplicationController::make()->setName('rc')->setPodsSelectors([]),
        'job' => Resources\Job::make()->setName('migrate')->setTtl()->setTemplate($template),
        'cron_job' => Resources\CronJob::make()->setName('nightly')->setSchedule('0 3 * * *')->suspend()->setConcurrencyPolicy('Forbid')->setSuccessfulJobsHistoryLimit(1)->setFailedJobsHistoryLimit(2)->setJobTemplate(Resources\Job::make()->setTtl(60)->setTemplate($template)),
        'service' => Resources\Service::make()->setName('web')->setType('LoadBalancer')->setPorts([Port::http(8080)])->addPort(Port::make()->setAttribute('name', 'metrics')->setAttribute('port', 9090))->useLocalTrafficPolicy()->setSelectors(['app' => 'web'])->addSelector('tier', 'front'),
        'service_empty_selector' => Resources\Service::make()->setName('headless')->setSelectors([])->useClusterTrafficPolicy(),
        'config_map' => Resources\ConfigMap::make()->setName('cfg')->setData(['nginx.conf' => 'server {}', '0' => 'zero'])->addData('extra', 'yes')->removeData('0'),
        'config_map_emptied' => Resources\ConfigMap::make()->setName('cfg')->addData('a', 'b')->removeData('a'),
        'secret' => Resources\Secret::make()->setName('creds')->setType('Opaque')->setData(['password' => 's3cret', '.dockerconfigjson' => '{}'])->addData('user', 'admin'),
        'secret_tls' => Resources\Secret::make()->setName('tls')->asTlsCertificate("-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n", "-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----\n"),
        'ingress' => Resources\Ingress::make()->setName('web')->setIngressClassName('nginx')->addRule('example.com', '/', 'web', 80)->addRule('api.example.com', '/v1', 'api', 8080, 'Exact')->addTls(['example.com'], 'web-tls'),
        'horizontal_pod_autoscaler' => Resources\HorizontalPodAutoscaler::make()->setName('web')->setScaleTargetRef('Deployment', 'web')->setMinReplicas(2)->setMaxReplicas(10),
        'network_policy' => Resources\NetworkPolicy::make()->setName('deny')->setPodSelector([])->setPolicyTypes(['Ingress', 'Egress'])->addIngressRule(['from' => [['podSelector' => ['matchLabels' => ['app' => 'web']]]]])->addEgressRule(['to' => []]),
        'network_policy_selector' => Resources\NetworkPolicy::make()->setName('web')->setPodSelector(['app' => 'web']),
        'resource_quota' => Resources\ResourceQuota::make()->setName('quota')->setHard(['pods' => '10', 'requests.cpu' => '4']),
        'limit_range' => Resources\LimitRange::make()->setName('limits')->addLimit(['type' => 'Container', 'default' => ['cpu' => '500m']]),
        'persistent_volume' => Resources\PersistentVolume::make()->setName('pv')->setSource('hostPath', ['path' => '/tmp'])->setSource('nfs', ['server' => 'nfs.local', 'path' => '/exports'])->setCapacity(5)->setAccessModes(['ReadWriteMany'])->setMountOptions(['nfsvers=4.1'])->setStorageClassName('nfs'),
        'persistent_volume_claim' => Resources\PersistentVolumeClaim::make()->setName('data')->setCapacity(500, 'Mi')->setAccessModes(['ReadWriteOnce'])->setStorageClassName('fast')->setSelectors(['tier' => 'gold']),
        'storage_class' => Resources\StorageClass::make()->setName('fast')->setAttribute('provisioner', 'kubernetes.io/no-provisioner')->setMountOptions(['debug'])->setParameters(['type' => 'pd-ssd']),
        'cluster_role' => Resources\ClusterRole::make()->setName('reader')->addRule([''], ['pods'], ['get', 'list'])->addRule(['apps'], ['deployments'], ['*']),
        'cluster_role_binding' => Resources\ClusterRoleBinding::make()->setName('reader')->setRoleRef('reader')->addSubject('User', 'ada')->addSubject('ServiceAccount', 'ci', 'tools'),
        'role' => Resources\Role::make()->setName('reader')->addRule([''], ['configmaps'], ['get']),
        'role_binding' => Resources\RoleBinding::make()->setName('reader')->setRoleRef('reader')->addSubject('Group', 'devs')->addSubject('ServiceAccount', 'ci')->addSubject('ServiceAccount', 'deployer', 'ops'),
        'role_binding_cluster_role' => Resources\RoleBinding::make()->setName('admin')->setRoleRef('admin', 'ClusterRole'),
        'service_account' => Resources\ServiceAccount::make()->setName('ci')->addSecret('ci-token')->addImagePullSecret('regcred')->setAutomountServiceAccountToken(false),
        'namespace' => Resources\KubernetesNamespace::make()->setName('prod')->setLabels(['team' => 'core']),
        'traefik_ingress_route' => Resources\TraefikIngressRoute::make()->setName('web')->setEntryPoints(['websecure'])->addRoute(
            TraefikRoute::hostRule('example.com')->addMiddleware('https')->addMiddleware('auth', 'security')->addService(TraefikService::to('web', '80'))->addService(TraefikService::to('web', 'http')),
        )->addRoute(TraefikRoute::pathRule('/api')->addService(TraefikService::to('api', 8080))),
        'traefik_middleware' => Resources\TraefikMiddleware::make()->setName('https')->redirectToScheme(),
        'traefik_middleware_temporary' => Resources\TraefikMiddleware::make()->setName('http')->redirectToScheme('http', false),
        'traefik_servers_transport' => Resources\TraefikServersTransport::make()->setName('backend')->setServerName('backend.local')->insecureSkipVerify()->setRootCAsSecrets(['ca'])->setCertificatesSecrets(['client']),
        'traefik_tls_option' => Resources\TraefikTlsOption::make()->setName('modern')->setMinVersion('VersionTLS12')->setMaxVersion('VersionTLS13')->setCipherSuites(['TLS_AES_128_GCM_SHA256']),
        'traefik_tls_store' => Resources\TraefikTlsStore::make()->setName('default')->setDefaultCertificate('wildcard'),
        'custom_resource' => (new ContractApplication)->setName('shop')->setAttribute('spec.replicas', 2)->addToAttribute('spec.domains', 'shop.example.com')->setAttribute('spec.ratio', 0.5)->setAttribute('spec.whole', 1.0)->setAttribute('spec.big', 1.0e25)->setAttribute('spec.tiny', 0.000015)->setAttribute('spec.sum', 0.1 + 0.2)->setAttribute('spec.flag', true)->setAttribute('spec.none', null),
        'generic_resource' => Resource::make(['kind' => 'Widget', 'apiVersion' => 'example.com/v2', 'metadata' => ['name' => 'w'], 'spec' => new EmptyObject, 'list' => []]),
    ];

    $out = [];

    foreach ($manifests as $case => $resource) {
        $out[$case] = $resource->toJson($pretty);
    }

    $out['delete_options'] = Type::make()->setPropagationPolicy('Foreground')->setAttribute('kind', 'DeleteOptions')->setAttribute('apiVersion', 'v1')->toJson($pretty);
    $out['decoded_round_trip'] = Resources\Pod::make(JsonPayload::decode('{"metadata":{"name":"p","labels":{}},"spec":{"containers":[{"name":"a","resources":{},"ports":[]}],"securityContext":{}},"status":{}}'))->toJson($pretty);

    kubernetesContract('manifests.json', $out);
});

it('pins how answers are parsed', function (): void {
    $cluster = contractCluster();
    $out = [];

    $lists = [
        'list' => '{"kind":"PodList","metadata":{"continue":"c2","remainingItemCount":7},"items":[{"metadata":{"name":"a","namespace":"apps"}},{"kind":"Pod","apiVersion":"v1","metadata":{"name":"b","namespace":"prod"}}]}',
        'list_last_page' => '{"metadata":{"continue":"","remainingItemCount":"3"},"items":[]}',
        'list_without_items' => '{"metadata":{}}',
        'list_not_json' => 'oops',
        'list_odd_items' => '{"items":["x",{"metadata":{"name":"c"}}],"metadata":{"remainingItemCount":"many"}}',
    ];

    foreach ($lists as $case => $body) {
        ContractQueue::$responses = [[200, $body]];
        $page = $cluster->deployments()->getPage();
        $out['pages'][$case] = [
            'body' => $body,
            'items' => $page->items->map(static fn (Resource $item): array => [
                'name' => $item->getName(),
                'namespace' => $item->getNamespace(),
                'kind' => $item->getKind(),
                'apiVersion' => $item->getVersion(),
                'exists' => $item->exists(),
            ])->all(),
            'continue' => $page->continue,
            'remainingItemCount' => $page->remainingItemCount,
            'hasMore' => $page->hasMore(),
        ];
    }

    foreach ([
        'full' => ['metadata' => ['name' => 'web', 'namespace' => 'apps', 'resourceVersion' => '9'], 'spec' => ['replicas' => 4], 'status' => ['replicas' => 2, 'selector' => 'app=web']],
        'strings' => ['metadata' => ['name' => '', 'namespace' => ''], 'spec' => ['replicas' => '3'], 'status' => ['replicas' => 'x']],
        'empty' => [],
        'wrong_shapes' => ['metadata' => 'x', 'spec' => [], 'status' => null],
    ] as $case => $payload) {
        $scale = Scale::fromResponse($payload);
        $out['scales'][$case] = ['payload' => $payload === [] ? new stdClass : $payload, 'scale' => (array) $scale];
    }

    foreach ([
        'full' => '{"major":"1","minor":"34+","gitVersion":"v1.34.2","gitCommit":"abc","gitTreeState":"clean","buildDate":"2026-01-01T00:00:00Z","goVersion":"go1.25","compiler":"gc","platform":"linux/amd64"}',
        'scalars' => '{"major":1,"minor":2.5,"gitVersion":true,"gitCommit":null,"platform":["x"]}',
        'empty' => '{}',
    ] as $case => $body) {
        $out['versions'][$case] = ['body' => $body, 'version' => (array) VersionInfo::fromResponse((array) json_decode($body, true))];
    }

    foreach (['v1.34.2', '1.29', 'v2', 'garbage', ''] as $gitVersion) {
        $out['git_versions'][$gitVersion] = (array) VersionInfo::fromGitVersion($gitVersion);
    }

    foreach ([
        'full' => '{"spec":{"audiences":["vault",3,"api"],"boundObjectRef":{"kind":"Pod","apiVersion":"v1","name":"web-0","uid":"u-1","extra":4}},"status":{"token":"tok","expirationTimestamp":"2026-01-02T04:04:05Z"}}',
        'offset' => '{"status":{"token":"tok","expirationTimestamp":"2026-01-02T06:04:05.123456+02:00"}}',
        'lowercase' => '{"status":{"token":"tok","expirationTimestamp":"2026-01-02t04:04:05z"}}',
        'no_token' => '{"status":{"token":"","expirationTimestamp":"2026-01-02T04:04:05Z"}}',
        'bad_expiry' => '{"status":{"token":"tok","expirationTimestamp":"tomorrow"}}',
        'no_status' => '{}',
    ] as $case => $body) {
        try {
            $token = ServiceAccountToken::fromResponse(contractResponse(201, $body));
            $result = [
                'token' => $token->token,
                'expiresAt' => $token->expiresAt->format('Y-m-d\TH:i:s.u\Z'),
                'audiences' => $token->audiences,
                'boundObjectRef' => $token->boundObjectRef,
                'expiredNow' => $token->isExpired(),
                'expiredLater' => $token->isExpired(Carbon::parse('2026-01-03T00:00:00Z')),
            ];
        } catch (KubernetesException $e) {
            $result = ['error' => $e->getMessage()];
        }

        $out['tokens'][$case] = ['body' => $body, 'result' => $result];
    }

    foreach ([
        'events' => "{\"type\":\"ADDED\",\"object\":{\"metadata\":{\"name\":\"a\"}}}\n\n  \n{\"type\":\"MODIFIED\",\"object\":{\"kind\":\"Pod\",\"metadata\":{\"name\":\"b\"}}}\n{\"type\":\"DELETED\",\"object\":{\"metadata\":{\"name\":\"c\"}}}\n{\"object\":\"nope\"}\n{\"type\":\"BOOKMARK\",\"object\":{\"metadata\":{\"name\":\"d\"}}}\n{\"type\":\"ADDED\",\"object\":{\"metadata\":{\"name\":\"partial\"}}}",
        'empty' => '',
    ] as $case => $body) {
        ContractQueue::$responses = [[200, $body]];
        $events = [];
        $cluster->pods()->watch(static function (WatchEvent $event) use (&$events): void {
            $events[] = [
                'type' => $event->type,
                'name' => $event->object->getName(),
                'kind' => $event->object->getKind(),
                'added' => $event->isAdded(),
                'modified' => $event->isModified(),
                'deleted' => $event->isDeleted(),
            ];
        });
        $out['watches'][$case] = ['body' => $body, 'events' => $events];
    }

    ContractQueue::$responses = [[200, "line 1\nline 2\r\npartial", ['Content-Type' => 'text/plain']]];
    $out['stream_logs'] = ['body' => "line 1\nline 2\r\npartial", 'lines' => iterator_to_array($cluster->pods()->setName('web-0')->streamLogs(), false)];

    foreach ([
        'success' => ["\x01hello ", "\x01world", "\x02warn", "\x03".'{"metadata":{},"status":"Success"}'],
        'exit_code' => ["\x01out", "\x03".'{"status":"Failure","reason":"NonZeroExitCode","details":{"causes":[{"reason":"ExitCode","message":"42"}]}}'],
        'failure_without_code' => ["\x03".'{"status":"Failure","message":"boom"}'],
        'empty_status' => ["\x03"],
        'no_status' => ["\x01partial", "\x00ignored", "\x04ignored", ''],
        'garbage_status' => ["\x03not json"],
        'split_status' => ["\x03".'{"status":', "\x03".'"Success"}'],
    ] as $case => $messages) {
        $parser = new ExecStreamParser;

        foreach ($messages as $message) {
            $parser->feed($message);
        }

        $result = $parser->result();
        $out['exec'][$case] = ['messages' => array_map(bin2hex(...), $messages), 'stdout' => $result->stdout, 'stderr' => $result->stderr, 'exitCode' => $result->exitCode, 'successful' => $result->successful(), 'completed' => $result->completed()];
    }

    foreach ([
        'short_binary' => '8203010203',
        'text_not_final' => '0102'.bin2hex('ab'),
        'masked' => '8285'.'01020304'.bin2hex('hello' ^ "\x01\x02\x03\x04\x01"),
        'length_126' => '827e0100'.str_repeat('61', 256),
        'length_127' => '827f0000000000010000'.str_repeat('62', 65536),
        'incomplete_header' => '82',
        'incomplete_extended' => '827e01',
        'incomplete_payload' => '8205616263',
        'incomplete_mask' => '828501',
        'close' => '88020000',
        'ping' => '8900',
        'trailing' => '820161'.'8200',
    ] as $case => $hex) {
        $frame = WebSocketFrame::decode((string) hex2bin($hex));
        $out['frames'][$case] = [
            'buffer' => strlen($hex) > 200 ? ['prefix' => substr($hex, 0, 40), 'length' => strlen($hex) / 2] : $hex,
            'frame' => $frame === null ? null : [
                'fin' => $frame['fin'],
                'opcode' => $frame['opcode'],
                'payload' => strlen($frame['payload']) > 64 ? ['length' => strlen($frame['payload']), 'sha1' => sha1($frame['payload'])] : bin2hex($frame['payload']),
                'consumed' => $frame['consumed'],
            ],
        ];
    }

    foreach ([0, 1, 125, 126, 65535, 65536] as $length) {
        $encoded = WebSocketFrame::encode(str_repeat('x', $length));
        $headerLength = $length <= 125 ? 2 : ($length <= 65535 ? 4 : 10);
        $out['frame_headers'][(string) $length] = ['header' => bin2hex(substr($encoded, 0, $headerLength)), 'total' => strlen($encoded)];
    }

    $out['frame_headers']['pong'] = ['header' => bin2hex(substr(WebSocketFrame::encode('hi', WebSocketFrame::OPCODE_PONG), 0, 2)), 'total' => 8];

    $out['getters'] = contractGetters();

    kubernetesContract('responses.json', $out);
});

/**
 * @return array<string, mixed>
 */
function contractGetters(): array
{
    $iso = static fn (?Carbon $time): ?string => $time?->utc()->format('Y-m-d\TH:i:s\Z');

    $pod = Resources\Pod::make(JsonPayload::decode((string) json_encode([
        'metadata' => ['name' => 'web-0', 'namespace' => 'apps', 'labels' => ['app' => 'web'], 'annotations' => ['a' => 'b']],
        'spec' => [
            'containers' => [['name' => 'app', 'image' => 'nginx:1', 'ready' => true]],
            'initContainers' => [['name' => 'init']],
            'volumes' => [['name' => 'data', 'emptyDir' => new stdClass]],
            'imagePullSecrets' => [['name' => 'regcred']],
        ],
        'status' => [
            'phase' => 'Running',
            'qosClass' => 'Guaranteed',
            'message' => 'ok',
            'containerStatuses' => [
                ['name' => 'app', 'ready' => true, 'started' => true, 'restartCount' => 2, 'state' => ['running' => ['startedAt' => '2026-01-01T10:00:00Z']]],
                ['name' => 'side', 'ready' => false, 'state' => ['terminated' => ['startedAt' => '2026-01-01T09:00:00+01:00', 'reason' => 'Completed']]],
                ['name' => 'wait', 'state' => ['waiting' => ['reason' => 'CrashLoopBackOff']]],
                ['name' => 'none'],
            ],
            'initContainerStatuses' => [['name' => 'init', 'ready' => true, 'state' => ['terminated' => ['reason' => 'Completed']]]],
        ],
    ])));

    $statuses = array_map(static fn (ContainerStatus $status): array => [
        'name' => $status->getName(),
        'state' => $status->getState(),
        'startedAt' => $iso($status->getStartedAt()),
        'stateReason' => $status->getStateReason(),
        'ready' => $status->isReady(),
        'started' => $status->isStarted(),
        'restarts' => $status->restarts(),
    ], $pod->getContainerStatuses());

    $job = Resources\Job::make(['metadata' => ['name' => 'migrate'], 'status' => ['active' => 1, 'failed' => 2, 'succeeded' => 3, 'startTime' => '2026-01-01T10:00:00Z', 'completionTime' => '2026-01-01T10:02:05Z', 'message' => 'done']]);
    $running = Resources\Job::make(['metadata' => ['name' => 'run'], 'status' => ['startTime' => '2026-01-01T10:00:00Z']]);
    $cron = Resources\CronJob::make(['spec' => ['schedule' => '* * * * *'], 'status' => ['lastScheduleTime' => '2026-01-01T10:00:00Z', 'lastSuccessfulTime' => '2026-01-01T09:00:00Z']]);
    $event = Resources\Event::make(['reason' => 'BackOff', 'message' => 'Back-off', 'type' => 'Warning', 'count' => 5, 'involvedObject' => ['kind' => 'Pod', 'name' => 'web-0'], 'firstTimestamp' => '2026-01-01T10:00:00Z', 'lastTimestamp' => '2026-01-01T11:00:00Z']);
    $endpoints = Resources\Endpoints::make(['subsets' => [['addresses' => [['ip' => '10.0.0.1'], ['hostname' => 'x'], ['ip' => '10.0.0.2']], 'ports' => [['port' => 80], ['port' => '81']]], ['addresses' => [['ip' => '10.0.0.3']]]]]);
    $deployment = Resources\Deployment::make(['spec' => ['replicas' => 3, 'strategy' => ['type' => 'Recreate'], 'selector' => ['matchLabels' => ['app' => 'web']], 'template' => ['metadata' => ['labels' => ['app' => 'web']], 'spec' => ['containers' => [['name' => 'app']]]]], 'status' => ['availableReplicas' => 2, 'readyReplicas' => 1, 'replicas' => 3, 'unavailableReplicas' => 1, 'conditions' => [['type' => 'Available', 'status' => 'True']]]]);
    $secret = Resources\Secret::make(['type' => 'kubernetes.io/tls', 'data' => ['tls.crt' => base64_encode('CERT'), 'plain' => 'not base64!', '0' => base64_encode('zero')]]);
    $pv = Resources\PersistentVolume::make(['spec' => ['nfs' => ['server' => 'x'], 'capacity' => ['storage' => '5Gi'], 'accessModes' => ['ReadWriteOnce'], 'storageClassName' => 'nfs', 'mountOptions' => ['ro']], 'status' => ['phase' => 'Bound']]);
    $bare = Resources\PersistentVolume::make();

    return [
        'pod' => [
            'containers' => array_map(static fn (Container $container): array => $container->toArray(), $pod->getContainers()),
            'initContainers' => count($pod->getInitContainers()),
            'volumes' => array_map(static fn (Volume $volume): string => $volume->toJson(), $pod->getVolumes()),
            'imagePullSecrets' => $pod->getImagePullSecrets(),
            'statuses' => $statuses,
            'initStatuses' => count($pod->getInitContainerStatuses()),
            'containerStatus' => $pod->getContainerStatus('side')?->getName(),
            'missingStatus' => $pod->getContainerStatus('ghost')?->getName(),
            'initContainerStatus' => $pod->getInitContainerStatus('init')?->getState(),
            'containersReady' => $pod->containersReady(),
            'initContainersReady' => $pod->initContainersReady(),
            'qos' => $pod->getQos(),
            'qosDefault' => Resources\Pod::make()->getQos(),
            'statusMessage' => $pod->getStatusMessage(),
            'running' => $pod->isRunning(),
            'successful' => $pod->isSuccessful(),
            'failed' => $pod->hasFailed(),
            'phase' => $pod->getStatusPhase(),
            'phaseDefault' => Resources\Pod::make()->getStatusPhase('Pending'),
            'labels' => $pod->getLabels(),
            'label' => $pod->getLabel('app'),
            'labelDefault' => $pod->getLabel('ghost', 'none'),
            'annotation' => $pod->getAnnotation('a'),
            'containerReady' => $pod->getContainers()[0]->isReady(),
        ],
        'job' => [
            'active' => $job->getActivePodsCount(),
            'failed' => $job->getFailedPodsCount(),
            'succeeded' => $job->getSucceededPodsCount(),
            'start' => $iso($job->getStartTime()),
            'completion' => $iso($job->getCompletionTime()),
            'duration' => $job->getDurationInSeconds(),
            'message' => $job->getStatusMessage(),
            'completed' => $job->hasCompleted(),
            'runningDuration' => $running->getDurationInSeconds(),
            'runningCompleted' => $running->hasCompleted(),
            'podsSelectors' => $job->podsSelectors(),
            'ttl' => $job->getTtl(),
        ],
        'cronJob' => [
            'schedule' => $cron->getSchedule(),
            'suspended' => $cron->isSuspended(),
            'policy' => $cron->getConcurrencyPolicy(),
            'successfulLimit' => $cron->getSuccessfulJobsHistoryLimit(),
            'failedLimit' => $cron->getFailedJobsHistoryLimit(),
            'lastSchedule' => $iso($cron->getLastScheduleTime()),
            'lastSuccessful' => $iso($cron->getLastSuccessfulTime()),
        ],
        'event' => [
            'reason' => $event->getReason(),
            'message' => $event->getMessage(),
            'type' => $event->getType(),
            'count' => $event->getCount(),
            'involvedObject' => $event->getInvolvedObject(),
            'warning' => $event->isWarning(),
            'normal' => $event->isNormal(),
            'first' => $iso($event->getFirstTimestamp()),
            'last' => $iso($event->getLastTimestamp()),
        ],
        'endpoints' => [
            'subsets' => count($endpoints->getSubsets()),
            'subset' => $endpoints->getSubset(1),
            'missingSubset' => $endpoints->getSubset(9),
            'readyAddresses' => $endpoints->getReadyAddresses(),
            'ports' => $endpoints->getPorts(),
        ],
        'deployment' => [
            'replicas' => $deployment->getReplicas(),
            'replicasDefault' => Resources\Deployment::make()->getReplicas(),
            'strategy' => $deployment->getUpdateStrategy(),
            'conditions' => $deployment->getConditions(),
            'minReadySeconds' => $deployment->getMinReadySeconds(),
            'podsSelectors' => $deployment->getPodsSelectors(),
            'template' => $deployment->getTemplate()->toJson(),
            'available' => $deployment->getAvailableReplicasCount(),
            'ready' => $deployment->getReadyReplicasCount(),
            'desired' => $deployment->getDesiredReplicasCount(),
            'unavailable' => $deployment->getUnavailableReplicasCount(),
        ],
        'secret' => [
            'data' => $secret->getData(),
            'one' => $secret->getData('tls.crt'),
            'missing' => $secret->getData('ghost', 'default'),
            'type' => $secret->getType(),
        ],
        'persistentVolume' => [
            'source' => $pv->getSource(),
            'nfs' => $pv->getSource('nfs'),
            'noSource' => $bare->getSource(),
            'capacity' => $pv->getCapacity(),
            'accessModes' => $pv->getAccessModes(),
            'storageClass' => $pv->getStorageClassName(),
            'mountOptions' => $pv->getMountOptions(),
            'bound' => $pv->isBound(),
            'available' => $pv->isAvailable(),
        ],
        'service' => [
            'clusterDns' => Resources\Service::make(['metadata' => ['name' => 'web', 'namespace' => 'prod']])->getClusterDns(),
            'type' => Resources\Service::make()->getType(),
            'trafficPolicy' => Resources\Service::make()->getTrafficPolicy(),
            'ports' => array_map(static fn (Port $port): array => $port->toArray(), Resources\Service::make(['spec' => ['ports' => [['port' => 80, 'targetPort' => 'http']]]])->getPorts()),
        ],
        'namespace' => [
            'active' => Resources\KubernetesNamespace::make(['status' => ['phase' => 'Active']])->isActive(),
            'terminating' => Resources\KubernetesNamespace::make(['status' => ['phase' => 'Terminating']])->isTerminating(),
        ],
        'node' => [
            'info' => Resources\Node::make(['status' => ['nodeInfo' => ['kubeletVersion' => 'v1.34.0'], 'capacity' => ['cpu' => '4'], 'allocatable' => ['cpu' => '3800m'], 'images' => [['names' => ['nginx']]]]])->getInfo(),
        ],
        'hpa' => [
            'current' => Resources\HorizontalPodAutoscaler::make(['status' => ['currentReplicas' => 2, 'desiredReplicas' => 3]])->getCurrentReplicas(),
            'min' => Resources\HorizontalPodAutoscaler::make()->getMinReplicas(),
        ],
        'traefik' => [
            'routes' => array_map(static fn (TraefikRoute $route): array => $route->toArray(), Resources\TraefikIngressRoute::make(['spec' => ['routes' => [['match' => 'Host(`a`)', 'services' => [['name' => 'web', 'port' => 80]]]]]])->getRoutes()),
            'insecure' => Resources\TraefikServersTransport::make()->getInsecureSkipVerify(),
        ],
        'probe' => [
            'default' => Probe::make()->toArray(),
            'command' => Probe::make()->command(['true'])->getCommand(),
            'http' => Probe::http()->getHttp(),
            'tcp' => Probe::tcp(5432)->getTcp(),
        ],
        'dirty' => (static function (): array {
            $pod = Resources\Pod::make(['metadata' => ['name' => 'a']]);
            $clean = $pod->isDirty();
            $pod->setName('b');
            $dirty = $pod->isDirty();
            $original = $pod->getOriginal('metadata.name');
            $pod->discardChanges();
            $discarded = $pod->getName();
            $pod->setName('c')->sync();

            return ['clean' => $clean, 'dirty' => $dirty, 'original' => $original, 'discarded' => $discarded, 'synced' => $pod->isDirty(), 'toArrayKeepsClean' => (bool) $pod->toArray() && ! $pod->isDirty()];
        })(),
    ];
}

it('pins every error message', function (): void {
    $cluster = contractCluster();
    $out = [];

    $status = static fn (int $code, string $body, array $headers = ['Content-Type' => 'application/json']): string => (new KubernetesException(contractResponse($code, $body, $headers)))->getMessage();
    $redacted = static fn (int $code, string $body): string => (new KubernetesException(contractResponse($code, $body), redacted: true))->getMessage();
    $redirect = static fn (string $location, string $base = 'https://k8s.test:6443'): string => KubernetesException::redirectNotFollowed(contractResponse(302, '', $location === '' ? [] : ['Location' => $location]), $base)->getMessage();

    $out['api'] = [
        'status_message' => $status(409, '{"kind":"Status","reason":"AlreadyExists","message":"pods \"web\" already exists"}'),
        'reason_only' => $status(403, '{"reason":"Forbidden"}'),
        'bad_reason' => $status(500, '{"reason":"Not A Token","message":"  "}'),
        'html' => $status(502, '<html>Authorization: Bearer leaked</html>', ['Content-Type' => 'text/html']),
        'redacted' => $redacted(409, '{"reason":"AlreadyExists","message":"secret"}'),
        'redacted_no_reason' => $redacted(500, 'oops'),
        'redirect_absolute' => $redirect('https://login.example.com:8443/path?token=x'),
        'redirect_relative' => $redirect('/elsewhere?x=1'),
        'redirect_default_port' => $redirect('http://Example.COM/x'),
        'redirect_ipv6' => $redirect('https://[fd00::1]:6443/x'),
        'redirect_none' => $redirect(''),
        'redirect_bad_host' => $redirect('https://exa mple.com/'),
        'malformed' => KubernetesException::malformedResponse(contractResponse(201, '{}'), 'TokenRequest')->getMessage(),
    ];

    $api = new KubernetesException(contractResponse(422, '{"reason":"Invalid","message":"bad","details":{"name":"web","causes":[{"field":"spec"}]}}'));
    $out['api_accessors'] = ['status' => $api->status(), 'reason' => $api->reason(), 'apiMessage' => $api->apiMessage(), 'details' => $api->details(), 'noDetails' => (new KubernetesException(contractResponse(500, '[]')))->details()];

    $out['config'] = [
        'missing_url' => ClusterConfigurationException::missingUrl('prod')->getMessage(),
        'missing_url_ad_hoc' => ClusterConfigurationException::missingUrl(null)->getMessage(),
        'unknown_source' => ClusterConfigurationException::unknownSource('prod', 'ftp')->getMessage(),
        'invalid_setting_string' => ClusterConfigurationException::invalidSetting('kubernetes.client.options.timeout', 'a number of seconds (0 or more)', 'five')->getMessage(),
        'invalid_setting_empty' => ClusterConfigurationException::invalidSetting('k', 'x', '')->getMessage(),
        'invalid_setting_int' => ClusterConfigurationException::invalidSetting('k', 'x', -1)->getMessage(),
        'invalid_setting_bool' => ClusterConfigurationException::invalidSetting('k', 'x', true)->getMessage(),
        'invalid_setting_float' => ClusterConfigurationException::invalidSetting('k', 'x', 2.5)->getMessage(),
        'invalid_setting_array' => ClusterConfigurationException::invalidSetting('k', 'x', [])->getMessage(),
        'unbound' => ClusterConfigurationException::unbound('Pod')->getMessage(),
        'not_found' => ClusterNotFoundException::named('prod')->getMessage(),
        'no_url_request' => contractError(fn () => Cluster::make()->pods()->get()),
        'verify' => contractError(function (): void {
            config()->set('kubernetes.clusters.default', ['url' => 'https://k8s.example', 'verify' => 'ture']);
            Kubernetes::cluster();
        }),
    ];

    $out['resource'] = [
        'missing_name' => InvalidResourceException::missingName()->getMessage(),
        'unusable_name' => InvalidResourceException::unusableName('url')->getMessage(),
        'unknown' => InvalidResourceException::unknown('gizmos')->getMessage(),
        'segment_name' => contractError(fn () => PathSegment::name('../etc')),
        'segment_name_type' => contractError(fn () => PathSegment::name(42)),
        'segment_namespace' => contractError(fn () => PathSegment::namespace('Prod')),
        'segment_plural' => contractError(fn () => PathSegment::plural('pods/x')),
        'segment_api_version' => contractError(fn () => PathSegment::apiVersion('apps//v1')),
        'label_key' => contractError(fn () => $cluster->pods()->whereLabel('bad key', 'x')),
        'label_value' => contractError(fn () => $cluster->pods()->whereLabel('app', 'a,b')),
        'cluster_role_binding_subject' => contractError(fn () => Resources\ClusterRoleBinding::make()->addSubject('ServiceAccount', 'ci')),
        'job_selector' => contractError(fn () => Resources\Job::make()->podsSelectors()),
        'service_dns' => contractError(fn () => Resources\Service::make()->getClusterDns()),
        'volume_secret' => contractError(fn () => Volume::make()->fromSecret(Resources\Secret::make())),
        'traefik_host' => contractError(fn () => TraefikRoute::hostRule('a`) || Host(`b')),
        'traefik_path' => contractError(fn () => TraefikRoute::pathRule('api')),
        'token_unnamed' => contractError(fn () => $cluster->serviceAccounts()->requestToken()),
        'token_dry_run' => contractError(fn () => $cluster->serviceAccounts()->setName('ci')->dryRun()->requestToken()),
        'token_audience' => contractError(fn () => $cluster->serviceAccounts()->setName('ci')->requestToken(audiences: [' '])),
        'token_lifetime' => contractError(fn () => $cluster->serviceAccounts()->setName('ci')->requestToken(599)),
        'token_bind_kind' => contractError(fn () => $cluster->serviceAccounts()->setName('ci')->requestToken(boundTo: Resources\ConfigMap::make(['metadata' => ['name' => 'c', 'uid' => 'u']]))),
        'token_bind_uid' => contractError(fn () => $cluster->serviceAccounts()->setName('ci')->requestToken(boundTo: Resources\Pod::make(['metadata' => ['name' => 'p']]))),
    ];

    $out['scope'] = [
        'rescope' => contractError(fn () => $cluster->namespace('prod')->namespace('dev')),
        'all_namespaces' => contractError(fn () => $cluster->namespace('prod')->pods()->allNamespaces()),
        'ignore' => contractError(fn () => $cluster->namespace('prod')->pods()->ignoreNamespace()),
        'set_namespace' => contractError(fn () => $cluster->namespace('prod')->pods()->setNamespace('dev')),
        'default_namespace' => contractError(fn () => $cluster->namespace('prod')->withDefaultNamespace('dev')),
        'invalid' => contractError(fn () => $cluster->namespace('Prod')),
    ];

    $out['rate_limit'] = RateLimitExceededException::for('prod', 3)->getMessage();

    $out['kubeconfig'] = [
        'in_cluster_env' => contractError(function (): void {
            putenv('KUBERNETES_SERVICE_HOST');
            (new InClusterConfigLoader('/nope/token', '/nope/ca'))->load();
        }),
        'in_cluster_token' => contractError(function (): void {
            putenv('KUBERNETES_SERVICE_HOST=10.0.0.1');
            putenv('KUBERNETES_SERVICE_PORT=443');

            try {
                (new InClusterConfigLoader('/nope/token', '/nope/ca'))->load();
            } finally {
                putenv('KUBERNETES_SERVICE_HOST');
                putenv('KUBERNETES_SERVICE_PORT');
            }
        }),
    ];

    kubernetesContract('errors.json', $out);
});

it('pins the path, selector and naming rules', function (): void {
    $out = [];

    foreach (['web-0', 'system:controller:job', 'user@example.com', 'a+b', 'é', 'a.b_c~d', str_repeat('a', 253), str_repeat('a', 254), '.', '..', 'a/b', 'a%2F', 'a b', "a\tb", '', "a\x7Fb"] as $name) {
        $out['names'][] = ['name' => $name, 'segment' => contractError(fn () => throw new RuntimeException(PathSegment::name($name)))];
    }

    foreach (['default', 'kube-system', 'a', str_repeat('a', 63), str_repeat('a', 64), 'Prod', '-a', 'a-', 'a.b', '1abc'] as $namespace) {
        $out['namespaces'][$namespace] = contractError(fn () => throw new RuntimeException(PathSegment::namespace($namespace)));
    }

    foreach (['v1', 'apps/v1', 'traefik.io/v1alpha1', 'rbac.authorization.k8s.io/v1', 'apps//v1', '/v1', 'Apps/v1', 'apps/v1/x', ''] as $version) {
        $out['api_versions'][$version] = contractError(fn () => throw new RuntimeException(PathSegment::apiVersion($version)));
    }

    foreach ([
        ['app', 'web'], ['example.com/owner', 'a.b-c_d'], ['app', ''], ['a/b/c', 'x'], ['Example.com/x', 'y'], ['-app', 'x'], [str_repeat('a', 63), str_repeat('b', 63)], [str_repeat('a', 64), 'x'], ['app', str_repeat('b', 64)], ['app', 'a b'], ['app', '-x'], [str_repeat('a', 254).'/x', 'y'],
    ] as [$key, $value]) {
        $out['labels'][] = ['key' => $key, 'value' => $value, 'selector' => contractError(fn () => throw new RuntimeException((string) Resources\Pod::make()->whereLabel($key, $value)->getLabelSelector()))];
    }

    $rateKey = (new class
    {
        use InteractsWithRateLimits;

        public function key(string $url): string
        {
            return $this->clusterKey(Cluster::make()->url($url));
        }
    });

    foreach (['https://K8S.example:6443/', 'https://k8s.example:443', 'http://k8s.example:80', 'http://k8s.example:443', 'https://rancher.test/k8s/clusters/c-1/', 'https://[fd00::1]:6443', 'not a url', '', 'https://k8s.example'] as $url) {
        $out['rate_limit_keys'][$url] = $rateKey->key($url);
    }

    $query = new ReflectionMethod(HttpTransport::class, 'queryString');

    foreach ([
        'selector' => ['labelSelector' => 'env in (prod,stage),!canary', 'pretty' => 1],
        'special' => ['x' => 'a b&c#d+e/f?g=h~i', 'empty' => ''],
        'repeated' => ['command' => ['sh', '-c', 'echo hi'], 'stdout' => 'true'],
        'bools' => ['a' => true, 'b' => false, 'c' => null],
        'unicode' => ['q' => 'héllo 日本'],
    ] as $case => $params) {
        $out['query_strings'][$case] = $query->invoke(new HttpTransport, $params);
    }

    foreach ([['nginx', 'latest'], ['nginx', '1.27'], ['nginx', null], ['nginx:1.27', 'latest'], ['nginx@sha256:abc', 'latest'], ['registry:5000/app', 'v1'], ['registry:5000/app:v2', 'v1'], ['ghcr.io/org/app', 'main']] as [$image, $tag]) {
        $out['images'][] = ['image' => $image, 'tag' => $tag, 'result' => Container::make()->setImage($image, $tag)->getImage()];
    }

    foreach (['db', 'tls.example.com', 'Weird_Name.With.Dots', str_repeat('very-long-secret-name.', 5), '-lead.trail-'] as $name) {
        $out['volume_names'][$name] = [
            'secret' => Volume::make()->fromSecret(Resources\Secret::make()->setName($name))->getName(),
            'configMap' => Volume::make()->fromConfigMap(Resources\ConfigMap::make()->setName($name))->getName(),
        ];
    }

    foreach (['example.com', 'a-b.c', 'localhost', str_repeat('a', 63).'.com', str_repeat('a', 64).'.com', 'a..b', '-a.com', 'a`b', 'exa mple.com', ''] as $host) {
        $out['traefik_hosts'][$host] = contractError(fn () => throw new RuntimeException((string) TraefikRoute::hostRule($host)->getAttribute('match')));
    }

    foreach (['/', '/api', '/a-b/c?d', 'api', '/a b', '/a`b', "/a\x01"] as $path) {
        $out['traefik_paths'][$path] = contractError(fn () => throw new RuntimeException((string) TraefikRoute::pathRule($path)->getAttribute('match')));
    }

    foreach ([80, '80', 'http', '08', ' 80', '-1'] as $port) {
        $out['traefik_ports'][] = ['port' => $port, 'sent' => TraefikService::to('web', $port)->getAttribute('port')];
    }

    foreach ([
        '/version',
        '/api/v1/pods',
        '/api/v1/namespaces/apps/pods/web-0/log',
        '/apis/apps/v1/namespaces/prod/deployments/web/scale',
        '/api/v1/namespaces',
        '/api/v1/namespaces/prod',
        '/apis/rbac.authorization.k8s.io/v1/clusterroles/system:controller:job',
        '/api/v1/namespaces/apps/pods/a%2Bb?pretty=1',
        '/healthz',
        '/apis/apps',
    ] as $path) {
        $api = ApiPath::parse($path);
        $out['api_paths'][$path] = [...(array) $api, 'isResource' => $api->isResource(), 'label' => $api->label()];
    }

    $kinds = [];

    foreach (['clusterRoles', 'clusterRoleBindings', 'configMaps', 'cronJobs', 'daemonSets', 'deployments', 'endpoints', 'events', 'horizontalPodAutoscalers', 'ingresses', 'jobs', 'limitRanges', 'namespaces', 'networkPolicies', 'nodes', 'persistentVolumes', 'persistentVolumeClaims', 'pods', 'replicaSets', 'replicationControllers', 'resourceQuotas', 'roles', 'roleBindings', 'secrets', 'serviceAccounts', 'services', 'statefulSets', 'storageClasses', 'traefikIngressRoutes', 'traefikMiddlewares', 'traefikServersTransports', 'traefikTlsOptions', 'traefikTlsStores'] as $accessor) {
        /** @var resource $resource */
        $resource = contractCluster()->{$accessor}();
        $kinds[$accessor] = ['kind' => $resource->getKind(), 'apiVersion' => $resource->getVersion(), 'plural' => $resource->getPluralKind(), 'namespaced' => $resource->usesNamespaces()];
    }

    $out['kinds'] = $kinds;

    foreach (['Application', 'Policy', 'Gateway', 'HTTPRoute', 'Certificate', 'Issuer', 'ClusterIssuer', 'Box', 'Bus', 'Status', 'Index', 'Proxy', 'Leaf', 'Knife', 'Child', 'Person', 'Mouse', 'Data', 'Equipment', 'Information', 'Series', 'Sheep', 'Middleware', 'Endpoints', 'Alias', 'Quiz', 'Matrix', 'Vertex', 'Analysis', 'Crisis', 'Hero', 'Photo', 'Video', 'Radio', 'Day', 'Key', 'Query', 'Story', 'Wolf', 'Roof', 'Chef', 'Life', 'Wife', 'Safe', 'Man', 'Woman', 'Foot', 'Tooth', 'Goose', 'Ox', 'Cactus', 'Octopus', 'Virus', 'Campus', 'Bonus', 'Fish', 'News', 'Audio', 'Software', 'Feedback', 'Address', 'Class', 'Glass', 'Bash', 'Watch', 'Search', 'Fox', 'Buzz', 'Quota', 'Schema', 'Datum', 'Medium', 'Criterion', 'Phenomenon', 'Cache', 'Route', 'Node', 'Volume'] as $word) {
        $out['plurals'][$word] = Str::plural(strtolower($word));
    }

    $out['exec_paths'] = [
        Resources\Pod::make(['metadata' => ['name' => 'web-0', 'namespace' => 'apps']])->getExecPath(['sh', '-c', 'echo "a b" && ls ~/x'], null, false),
    ];

    kubernetesContract('support.json', $out);
});

it('pins how kubeconfig files resolve', function (): void {
    $dir = sys_get_temp_dir().'/k8s-contract-'.Str::random(8);
    @mkdir($dir.'/sub', 0777, true);
    file_put_contents($dir.'/token.txt', "  file-token\n");
    file_put_contents($dir.'/sub/client.crt', 'CERT-FILE');

    $ca = base64_encode("-----BEGIN CERTIFICATE-----\nCA\n-----END CERTIFICATE-----\n");
    $cert = base64_encode('CLIENT-CERT');
    $key = base64_encode('CLIENT-KEY');

    $files = [
        'kubectl' => <<<YAML
            apiVersion: v1
            kind: Config
            preferences: {}
            current-context: orbstack
            clusters:
            - cluster:
                certificate-authority-data: {$ca}
                server: https://127.0.0.1:26443
              name: orbstack
            contexts:
            - context:
                cluster: orbstack
                namespace: apps
                user: orbstack
              name: orbstack
            users:
            - name: orbstack
              user:
                client-certificate-data: {$cert}
                client-key-data: {$key}
            YAML,
        'token' => <<<'YAML'
            # a hand-written kubeconfig
            apiVersion: v1
            current-context: "prod"   # quoted
            clusters:
              - name: prod
                cluster:
                  server: 'https://k8s.example.com:6443'
                  insecure-skip-tls-verify: true
                  certificate-authority: ca.crt
            users:
              - name: admin
                user:
                  token: "abc.def-ghi"
            contexts:
              - name: prod
                context: {cluster: prod, user: admin}
              - name: other
                context:
                  cluster: prod
                  user: admin
                  namespace: ''
            YAML,
        'token_file' => <<<'YAML'
            apiVersion: v1
            current-context: ctx
            clusters:
            - name: c
              cluster:
                server: https://k8s.example.com
                insecure-skip-tls-verify: "no"
            users:
            - name: u
              user:
                tokenFile: ./token.txt
                client-certificate: sub/client.crt
                client-key: /abs/client.key
            contexts:
            - name: ctx
              context:
                cluster: c
                user: u
            YAML,
        'flow' => '{"apiVersion":"v1","current-context":"a","clusters":[{"name":"a","cluster":{"server":"https://json.example"}}],"users":[{"name":"a","user":{"token":"json-token"}}],"contexts":[{"name":"a","context":{"cluster":"a","user":"a"}}]}',
        'block_scalar' => <<<'YAML'
            current-context: a
            clusters:
            - name: a
              cluster:
                server: >-
                  https://folded.example
            users:
            - name: a
              user:
                token: |
                  literal-token
            contexts:
            - name: a
              context:
                cluster: a
                user: a
            YAML,
        'exec' => <<<'YAML'
            current-context: a
            clusters:
            - name: a
              cluster: {server: https://x}
            users:
            - name: a
              user:
                exec:
                  command: aws
            contexts:
            - name: a
              context: {cluster: a, user: a}
            YAML,
        'auth_provider' => "current-context: a\nclusters:\n- name: a\n  cluster: {server: https://x}\nusers:\n- name: a\n  user:\n    auth-provider: {name: gcp}\ncontexts:\n- name: a\n  context: {cluster: a, user: a}\n",
        'basic' => "current-context: a\nclusters:\n- name: a\n  cluster: {server: https://x}\nusers:\n- name: a\n  user:\n    username: admin\n    password: hunter2\ncontexts:\n- name: a\n  context: {cluster: a, user: a}\n",
        'no_server' => "current-context: a\nclusters:\n- name: a\n  cluster: {}\nusers:\n- name: a\n  user: {}\ncontexts:\n- name: a\n  context: {cluster: a, user: a}\n",
        'no_context' => "clusters: []\n",
        'missing_user' => "current-context: a\nclusters:\n- name: a\n  cluster: {server: https://x}\ncontexts:\n- name: a\n  context: {cluster: a, user: ghost}\n",
        'bad_insecure' => "current-context: a\nclusters:\n- name: a\n  cluster: {server: https://x, insecure-skip-tls-verify: maybe}\nusers:\n- name: a\n  user: {}\ncontexts:\n- name: a\n  context: {cluster: a, user: a}\n",
        'bad_base64' => "current-context: a\nclusters:\n- name: a\n  cluster: {server: https://x, certificate-authority-data: '!!!'}\nusers:\n- name: a\n  user: {}\ncontexts:\n- name: a\n  context: {cluster: a, user: a}\n",
        'bad_token_file' => "current-context: a\nclusters:\n- name: a\n  cluster: {server: https://x}\nusers:\n- name: a\n  user: {tokenFile: missing.txt}\ncontexts:\n- name: a\n  context: {cluster: a, user: a}\n",
        'not_yaml' => "current-context: a\nclusters: [unclosed\n  token: secret-value\n",
    ];

    $describe = static function (KubeConfig|string $config) use ($dir): array {
        if (is_string($config)) {
            return ['error' => str_replace($dir, '{dir}', $config)];
        }

        $file = static fn (?string $path): ?string => $path === null ? null : (str_starts_with($path, $dir) || str_starts_with($path, '/abs') ? str_replace($dir, '{dir}', $path) : 'temp:'.(string) @file_get_contents($path));

        return [
            'server' => $config->server,
            'token' => $config->token,
            'tokenFile' => $config->tokenFile === null ? null : str_replace($dir, '{dir}', $config->tokenFile),
            'clientCertificate' => $file($config->clientCertificatePath),
            'clientKey' => $file($config->clientKeyPath),
            'certificateAuthority' => $file($config->certificateAuthorityPath),
            'verify' => $config->verify,
            'namespace' => $config->namespace,
            'hasClientCertificate' => $config->hasClientCertificate(),
        ];
    };

    $load = static function (?string $path, ?string $context = null): KubeConfig|string {
        try {
            return (new KubeConfigLoader)->load($path, $context);
        } catch (KubeConfigException $e) {
            return $e->getMessage();
        }
    };

    $out = [];

    foreach ($files as $case => $yaml) {
        $path = "{$dir}/{$case}.yaml";
        file_put_contents($path, $yaml);
        $out[$case] = ['yaml' => $yaml, 'resolved' => $describe($load($path))];
    }

    $out['token']['other_context'] = $describe($load("{$dir}/token.yaml", 'other'));
    $out['token']['unknown_context'] = $describe($load("{$dir}/token.yaml", 'ghost'));
    $out['missing_file'] = ['resolved' => $describe($load("{$dir}/ghost.yaml"))];

    // KUBECONFIG merge: first current-context and first entry of a name win; missing files are skipped.
    $previous = getenv('KUBECONFIG');
    putenv('KUBECONFIG='.implode(PATH_SEPARATOR, ["{$dir}/ghost.yaml", "{$dir}/token_file.yaml", "{$dir}/token.yaml", "{$dir}/token_file.yaml"]));
    $out['merged'] = [
        'files' => ['ghost.yaml', 'token_file.yaml', 'token.yaml', 'token_file.yaml'],
        'resolved' => $describe($load(null)),
        'prod' => $describe($load(null, 'prod')),
    ];
    putenv($previous === false ? 'KUBECONFIG' : "KUBECONFIG={$previous}");

    kubernetesContract('kubeconfig.json', $out);
})->skip(fn (): bool => DIRECTORY_SEPARATOR !== '/', 'paths are POSIX');

/** Symfony's answer as JSON can carry it: non-finite floats become 'INF' / '-INF' / 'NAN'. */
function contractYaml(mixed $value): mixed
{
    if (is_array($value)) {
        return array_map(contractYaml(...), $value);
    }

    if (is_float($value) && ! is_finite($value)) {
        return is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF');
    }

    return $value;
}

it('pins the YAML a kubeconfig may use', function (): void {
    $cases = [
        // documents and directives
        "---\na: 1",
        "%YAML 1.2\na: 1",
        "%YAML 1.2\n---\na: 1",
        "a: 1\n...",
        "a: 1\n...\nb: 2",
        "a: 1\n---\nb: 2",
        "a: 1\n%x",
        "# only a comment\n",
        '',
        // plain scalars
        "a: ~\nb: null\nc: NULL\nd: ''\ne: \"\"\nf:",
        "a: true\nb: FALSE\nc: on\nd: yes\ne: no",
        "a: 12\nb: +12\nc: -7\nd: 1_000\ne: 0123\nf: -0\ng: 0\nh: 9223372036854775808",
        "a: 0x1A\nb: 0o17\nc: -0o17\nd: 0b101\ne: -0x1A\nf: 0x_1F",
        "a: 1.5\nb: -.5\nc: 1e3\nd: 1.5e-2\ne: 0.\nf: 1.0\ng: 1_0.5",
        "a: .inf\nb: -.Inf\nc: .NaN\nd: +.inf",
        "a: 2001-12-14\nb: 2001-12-14t21:59:43.10-05:00\nc: 2001-12-14 21:59:43\nd: 2001-12-14T21:59:43Z\ne: 12:30\nf: 2001-02-30",
        "a: https://x:1\nb: a#b\nc: x # comment\nd: a: b",
        "a: one\n  two\nb: x",
        // quoted scalars
        'a: "\\0\\a\\b\\t\\n\\v\\f\\r\\e\\ \\"\\/\\\\\\N\\_\\L\\P\\x41\\u00e9\\U0001F600"',
        'a: "\\q"',
        "a: 'it''s'\nb: \"say \\\"hi\\\"\"",
        "a: \"one\n  two\"",
        "a: \"one\n\n  two\"",
        "a: \"one\\\n  two\"",
        "a: 'x\n  y\n  z'",
        "a: \"unterminated\nb: c",
        'a: "x" y',
        // block scalars
        "a: |\n  one\n  two\n\nb: x",
        "a: |-\n  one\n",
        "a: |+\n  one\n\n",
        "a: >\n  one\n  two\n\n  three\n",
        "a: >-\n  one\n  two\n",
        "a: |\n  one\n   two\n  three\n",
        "a: |2\n   x\n",
        "a: |x\n  y",
        'a: |x',
        // flow collections
        'a: {b: c, d: [1, 2], e: }',
        'a: {b, c: d}',
        'a: {b: c d}',
        'a: [1, {b: c}, [2]]',
        'a: {b: [}',
        'a: [a, b',
        "a: {'b': \"c\", d: 'e''f'}",
        'a: [ ]',
        'a: [x]  y',
        'a: {b: "c, d"}',
        'a: {b: c,}',
        'a: [1, 2,]',
        'a: {? b}',
        'a: [x: y]',
        'a: [x: y: z]',
        "a: [x\n  , y]",
        "a: {b: c\n  , d: e}",
        // block collections
        "- a\n- b: c\n  d: e\n-\n  - f",
        "a:\n  - b\n  - c\nd: e",
        "a:\n- b\n- c",
        "a: 1\na: 2",
        "a:\n\tb: 1",
        "a: 1\n  b: 2",
        // anchors, aliases and merge keys
        "a: &x\n  b: c\nd: *x",
        "a: &x 1\nb: *x",
        "a: &x {b: c}\nd:\n  <<: *x\n  e: f",
        "x: &x {a: 1}\ny: &y {b: 2}\nz:\n  <<: [*x, *y]\n  c: 3",
        "x: &x {a: 1, b: 1}\nz:\n  a: 2\n  <<: *x",
        'a: *nope',
        'a: [&y 1, *y]',
        "- &z q\n- *z",
        'a: {<<: {b: c}, d: e}',
        "<<: {b: c}\nd: e",
        "a: |\n  x\nb: [*x]",
        "a: {b: &x c}\nd: *x",
        "a: &x\n- 1\n- 2\nb: *x",
        // tags
        "a: !!str 1\nb: !!str\nc: ! x",
        'a: !!binary aGk=',
        "a: !!int '7'\nb: !!float 1\nc: !!bool true\nd: !!null\ne: !!int 0x1A",
        'a: !custom x',
        "a: !php/const PHP_EOL\nb: !php/object x",
        'a: !!int x',
        // block scalars in sequences, tagged block scalars, the document's last line break
        "- |\n  x\n- y",
        "a:\n- |\n  x\n  z\n- >-\n  q\n  r",
        "- &a\n  b: c\n- *a",
        '- !!str 1',
        "a: !!str |\n  x",
        "- \"multi\n  line\"",
        '--- a: 1',
        "&root\na: 1",
        "a: 'x' # c\nb: \"y\" # d",
        "a: !!str |\n  x\n  y\n",
        "a: !!int |\n  7\n",
        "a: !!binary |\n  aGk=\n",
        "a: !!str >-\n  x\n  y\nb: 1",
        "a: ! |\n  x\n",
        "a: !custom |\n  x\n",
        "a: |\n  x",
        "a: |\n  x\nb: 1",
        "a: |+\n  x",
        "a: >\n  x\n  y",
        "- |\n  x",
        "a: |-\n  x\n",
        "a: |\n  x\n\n",
        "a: |+\n  x\n\n  ",
        "a: >\n  x\n\n",
    ];

    $out = [];

    foreach ($cases as $yaml) {
        try {
            $out[] = ['yaml' => $yaml, 'parsed' => contractYaml(Yaml::parse($yaml))];
        } catch (ParseException $e) {
            $out[] = ['yaml' => $yaml, 'error_line' => $e->getParsedLine()];
        }
    }

    kubernetesContract('yaml.json', $out);
});
