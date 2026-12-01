<?php

use App\Services\Kubernetes\Data\Manifest;
use App\Services\Kubernetes\KubernetesException;

const MANIFEST_JSON = '{"apiVersion":"apps/v1","kind":"Deployment","metadata":{"name":"web","namespace":"shop","uid":"u","resourceVersion":"5","annotations":{}},"spec":{"template":{"spec":{"volumes":[{"name":"tmp","emptyDir":{}}],"containers":[{"name":"main","image":"a:1"}],"tolerations":[]}}},"status":{"replicas":1}}';

it('keeps empty maps and empty lists apart, from JSON to YAML and back', function () {
    $manifest = Manifest::fromJson(MANIFEST_JSON);

    $yaml = $manifest->yaml();
    expect($yaml)->toMatch('~emptyDir: { *}~')->toContain('tolerations: []')->not->toContain('resourceVersion')->not->toContain('status')
        ->and(Manifest::fromYaml($yaml)->json())->toBe('{"apiVersion":"apps/v1","kind":"Deployment","metadata":{"name":"web","namespace":"shop","annotations":{}},"spec":{"template":{"spec":{"volumes":[{"name":"tmp","emptyDir":{}}],"containers":[{"name":"main","image":"a:1"}],"tolerations":[]}}}}')
        ->and([$manifest->uid(), $manifest->version(), (string) $manifest->ref()->namespace])->toBe(['u', '5', 'shop']);
});

it('reads YAML as Kubernetes means it', function () {
    $spec = Manifest::fromYaml("apiVersion: v1\nkind: X\nmetadata: {name: a}\nspec:\n  octal: 0o644\n  text: \"0644\"\n  float: 1.0\n  on: yes\n  many: |\n    a\n    b\n")->object->spec;

    expect((array) $spec)->toBe(['octal' => 420, 'text' => '0644', 'float' => 1.0, 'on' => 'yes', 'many' => "a\nb\n"]);
});

it('keeps numbers and texts as they are', function () {
    $json = '{"apiVersion":"v1","kind":"X","metadata":{"name":"a"},"data":{"date":"2026-01-01","number":"12","yes":"yes","on":"true","e":"1e3","null":"null","float":1.0,"big":9007199254740993,"lines":"a\nb\n","tilde":"~","space":" a ","octal":"0755"}}';

    expect(Manifest::fromYaml(Manifest::fromJson($json)->yaml())->json())->toBe($json);
});

it('refuses what is not one object', function (string $yaml) {
    expect(fn () => Manifest::fromYaml($yaml))->toThrow(KubernetesException::class);
})->with([
    'nothing' => '', 'a text' => 'hello', 'a list' => "- a\n- b", 'bad YAML' => "a: [1\nb: 2", 'two documents' => "apiVersion: v1\nkind: X\nmetadata: {name: a}\n---\napiVersion: v1",
    'no kind' => "apiVersion: v1\nmetadata: {name: a}", 'no name' => "apiVersion: v1\nkind: X\nmetadata: {}", 'no metadata' => "apiVersion: v1\nkind: X", 'list as metadata' => "apiVersion: v1\nkind: X\nmetadata: []",
    'a PHP object' => "apiVersion: v1\nkind: X\nmetadata: {name: a}\nspec: !php/object 'O:8:\"stdClass\":0:{}'", 'a PHP constant' => "apiVersion: v1\nkind: X\nmetadata: {name: a}\nspec: !php/const PHP_VERSION",
    'much text' => 'a: '.str_repeat('x', Manifest::MOST_BYTES),
    'a bomb' => "a: &a [x,x,x,x,x,x,x,x,x,x]\nb: &b [*a,*a,*a,*a,*a,*a,*a,*a,*a,*a]\nc: &c [*b,*b,*b,*b,*b,*b,*b,*b,*b,*b]\nd: &d [*c,*c,*c,*c,*c,*c,*c,*c,*c,*c]\ne: &e [*d,*d,*d,*d,*d,*d,*d,*d,*d,*d]\nf: &f [*e,*e,*e,*e,*e,*e,*e,*e,*e,*e]\napiVersion: v1\nkind: X\nmetadata: {name: a}",
    'much depth' => "apiVersion: v1\nkind: X\nmetadata: {name: a}\nspec: ".str_repeat('[', 120).str_repeat(']', 120),
]);

it('changes a place, and only that place', function () {
    $manifest = Manifest::fromJson(MANIFEST_JSON);
    $image = ['spec', 'template', 'spec', 'containers', 0, 'image'];
    $cpu = ['spec', 'template', 'spec', 'containers', 0, 'resources', 'limits', 'cpu'];

    $new = $manifest->with($image, 'a:2')->with($cpu, '1')->with(['spec', 'replicas'], 2);
    expect([$new->get($image), $new->get($cpu), $new->get(['spec', 'replicas'])])->toBe(['a:2', '1', 2])
        ->and($new->json())->toContain('"emptyDir":{}')
        ->and($manifest->get($image))->toBe('a:1')
        // Taken away, also what is then empty above it, but nothing that was empty before.
        ->and($new->with($cpu, null)->with($image, 'a:1')->with(['spec', 'replicas'], null)->json())->toBe($manifest->json())
        ->and($manifest->with(['spec', 'x', 'y'], null)->json())->toBe($manifest->json())
        ->and($manifest->get(['spec', 'nothing', 'here']))->toBeNull()
        ->and(fn () => $manifest->with(['spec', 'template', 'spec', 'containers', 3, 'image'], 'x'))->toThrow(KubernetesException::class);
});

it('knows whether two objects are the same to a person', function () {
    $json = json_decode(MANIFEST_JSON, true);
    $same = $json;
    $same['metadata']['resourceVersion'] = '99';
    $same['metadata']['annotations']['deployment.kubernetes.io/revision'] = '4';
    $same['status'] = ['replicas' => 9];
    $other = $json;
    $other['metadata']['annotations'] = ['a' => 'b'];
    $essence = fn (array $one): string => Manifest::fromJson(json_encode($one))->essence();

    expect($essence($same))->toBe($essence($json))
        ->and($essence(array_reverse($json)))->toBe($essence($json))
        ->and($essence($other))->not->toBe($essence($json));
});
