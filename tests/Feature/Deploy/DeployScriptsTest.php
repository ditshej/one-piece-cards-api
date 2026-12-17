<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

function sh(string $command, string $cwd, array $env = []): Process
{
    $gitHookEnv = collect(['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_PREFIX'])
        ->mapWithKeys(fn (string $name) => [$name => false])
        ->all();

    $process = Process::fromShellCommandline($command, $cwd, $env + $gitHookEnv + ['GIT_TERMINAL_PROMPT' => '0']);
    $process->run();

    return $process;
}

beforeEach(function () {
    $this->root = sys_get_temp_dir().'/deploy-test-'.bin2hex(random_bytes(4));
    File::makeDirectory("{$this->root}/bin", 0755, true);

    $git = 'git -c user.name=Test -c user.email=test@example.com';
    sh('git init -q --bare origin.git && git clone -q origin.git work 2>/dev/null', $this->root);
    File::copy(base_path('deploy.sh'), "{$this->root}/work/deploy.sh");
    File::copy(base_path('_deploy.sh'), "{$this->root}/work/_deploy.sh");
    File::put("{$this->root}/work/.env.deploy", "DEPLOY_USER=u\nDEPLOY_HOST=h\nDEPLOY_PORT=22\nDEPLOY_PATH=/p\nDEPLOY_PHP=/bin/true\n");
    sh("{$git} add -A -f && {$git} commit -q -m init && git push -q origin HEAD", "{$this->root}/work");

    File::put("{$this->root}/bin/ssh", "#!/bin/sh\ntouch \"\$(dirname \"\$0\")/ssh-called\"\n");
    chmod("{$this->root}/bin/ssh", 0755);
    $this->env = ['PATH' => "{$this->root}/bin:".getenv('PATH')];
});

afterEach(function () {
    File::deleteDirectory($this->root);
});

it('aborts deploy.sh without a v tag before connecting', function () {
    $process = sh('sh ./deploy.sh', "{$this->root}/work", $this->env);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('no release tag')
        ->and(file_exists("{$this->root}/bin/ssh-called"))->toBeFalse();
});

it('aborts deploy.sh for a non v tag argument', function () {
    $process = sh('sh ./deploy.sh foo', "{$this->root}/work", $this->env);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('not a release tag')
        ->and(file_exists("{$this->root}/bin/ssh-called"))->toBeFalse();
});

it('aborts deploy.sh for a tag that is not on origin', function () {
    $process = sh('sh ./deploy.sh v9.9.9', "{$this->root}/work", $this->env);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('not found on origin')
        ->and(file_exists("{$this->root}/bin/ssh-called"))->toBeFalse();
});

it('aborts deploy.sh for a pre-release tag', function () {
    $process = sh('sh ./deploy.sh v1.1.0-rc1', "{$this->root}/work", $this->env);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('not a release tag (vX.Y.Z)')
        ->and(file_exists("{$this->root}/bin/ssh-called"))->toBeFalse();
});

it('aborts _deploy.sh for a pre-release tag', function () {
    $process = sh('sh ./_deploy.sh v1.1.0-rc1', "{$this->root}/work", ['DEPLOY_PHP' => '/bin/true']);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('not a release tag (vX.Y.Z)');
});

it('deploys the newest vX.Y.Z tag from origin and skips pre-releases', function () {
    collect(['npm', 'rsync'])->each(function (string $tool) {
        File::put("{$this->root}/bin/{$tool}", "#!/bin/sh\nexit 0\n");
        chmod("{$this->root}/bin/{$tool}", 0755);
    });
    File::put("{$this->root}/bin/ssh", "#!/bin/sh\necho \"\$@\" > \"\$(dirname \"\$0\")/ssh-args\"\n");

    $git = 'git -c user.name=Test -c user.email=test@example.com';
    collect(['v1.9.0', 'v1.10.0', 'v1.10.1-rc1'])->each(
        fn (string $tag) => sh("{$git} tag {$tag} && git push -q origin {$tag}", "{$this->root}/work")
    );

    $process = sh('sh ./deploy.sh', "{$this->root}/work", $this->env);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(File::get("{$this->root}/bin/ssh-args"))->toContain("_deploy.sh 'v1.10.0'");
});

it('aborts _deploy.sh for a non v argument', function () {
    $process = sh('sh ./_deploy.sh main', "{$this->root}/work", ['DEPLOY_PHP' => '/bin/true']);

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getErrorOutput())->toContain('not a release tag');
});

it('checks out the tag detached in _deploy.sh', function () {
    $git = 'git -c user.name=Test -c user.email=test@example.com';
    sh("git tag v1.0.0 && git push -q origin v1.0.0 && {$git} commit -q --allow-empty -m later && git push -q origin HEAD", "{$this->root}/work");
    sh('git clone -q origin.git server 2>/dev/null', $this->root);

    $process = sh('sh ./_deploy.sh v1.0.0', "{$this->root}/server", ['DEPLOY_PHP' => '/bin/true']);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(trim(sh('git rev-parse --abbrev-ref HEAD', "{$this->root}/server")->getOutput()))->toBe('HEAD')
        ->and(trim(sh('git rev-parse HEAD', "{$this->root}/server")->getOutput()))
        ->toBe(trim(sh('git rev-parse v1.0.0^{commit}', "{$this->root}/work")->getOutput()));
});

it('has no branch deploy leftovers in the deploy files', function (string $file) {
    expect(File::get(base_path($file)))
        ->not->toContain('git pull')
        ->not->toContain('DEPLOY_BRANCH')
        ->not->toMatch('/\bmain\b/');
})->with(['deploy.sh', '_deploy.sh', '.env.deploy.example']);
