<?php

namespace Tests\Feature;

use App\Services\GitService;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Advanced target-branch selection for the Version Control dashboard:
 * updates default to main, other branches must exist on the remote, and
 * free-form/dangerous input is rejected server-side.
 */
class GitBranchSelectorTest extends TestCase
{
    private string $tmp;

    private string $clone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmp = sys_get_temp_dir().'/git-branch-selector-'.uniqid();
        mkdir($this->tmp, 0777, true);

        // Bare origin with main + feature/x, then a clone checked out on main.
        $this->git(['init', '--bare', '-b', 'main', $this->tmp.'/origin.git'], $this->tmp);
        $this->git(['clone', $this->tmp.'/origin.git', $this->tmp.'/seed'], $this->tmp);
        $seed = $this->tmp.'/seed';
        $this->git(['config', 'user.email', 'test@example.com'], $seed);
        $this->git(['config', 'user.name', 'Test'], $seed);
        file_put_contents($seed.'/app.txt', "main\n");
        $this->git(['add', '.'], $seed);
        $this->git(['commit', '-m', 'main commit'], $seed);
        $this->git(['push', 'origin', 'main'], $seed);
        $this->git(['checkout', '-b', 'feature/x'], $seed);
        file_put_contents($seed.'/app.txt', "feature\n");
        $this->git(['commit', '-am', 'feature commit'], $seed);
        $this->git(['push', 'origin', 'feature/x'], $seed);

        $this->git(['clone', $this->tmp.'/origin.git', $this->tmp.'/clone'], $this->tmp);
        $this->clone = $this->tmp.'/clone';
        $this->git(['config', 'user.email', 'test@example.com'], $this->clone);
        $this->git(['config', 'user.name', 'Test'], $this->clone);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->tmp]))->run();
        parent::tearDown();
    }

    /** @param array<int, string> $args */
    private function git(array $args, string $cwd): string
    {
        $process = new Process(array_merge(['git'], $args), $cwd);
        $process->mustRun();

        return trim($process->getOutput());
    }

    public function test_remote_branches_lists_origin_branches_with_main_first(): void
    {
        $branches = (new GitService)->remoteBranches($this->clone);

        $this->assertSame(['main', 'feature/x'], $branches);
    }

    public function test_default_target_is_main(): void
    {
        $service = new GitService;

        $this->assertSame('main', $service->defaultTargetBranch($this->clone));
        $this->assertSame('main', $service->resolveTargetBranch(null, $this->clone));
        $this->assertSame('main', $service->resolveTargetBranch('', $this->clone));
    }

    public function test_existing_remote_branch_is_accepted(): void
    {
        $this->assertSame(
            'feature/x',
            (new GitService)->resolveTargetBranch('feature/x', $this->clone)
        );
    }

    public function test_unknown_and_dangerous_branches_are_rejected(): void
    {
        $service = new GitService;

        foreach (['nope', '-rf', '--upload-pack=touch', '../main', 'main;rm', 'main branch', '/main', 'main/', 'origin/main'] as $bad) {
            $this->assertNull(
                $service->resolveTargetBranch($bad, $this->clone),
                "branch '{$bad}' must be rejected"
            );
        }
    }

    public function test_check_for_updates_targets_main_even_on_another_branch(): void
    {
        // Deploy sits on feature/x; a new commit lands on origin/main.
        $this->git(['checkout', 'feature/x'], $this->clone);
        $seed = $this->tmp.'/seed';
        $this->git(['checkout', 'main'], $seed);
        file_put_contents($seed.'/app.txt', "main v2\n");
        $this->git(['commit', '-am', 'main v2'], $seed);
        $this->git(['push', 'origin', 'main'], $seed);

        $result = (new GitService)->checkForUpdates($this->clone);

        $this->assertTrue($result['available']);
        $this->assertGreaterThanOrEqual(1, $result['commits_behind']);
        $this->assertSame('main v2', $result['remote_subject']);
    }

    public function test_blade_has_advanced_selector_and_no_small_check_button(): void
    {
        $blade = file_get_contents(
            resource_path('views/admin/settings/partials/_git.blade.php')
        );

        // The small unlabelled on-demand check button is gone; refresh stays
        // available through the labelled Check for Updates button.
        $this->assertStringNotContainsString('git-check-updates', $blade);
        $this->assertStringNotContainsString('triggerCheck', $blade);
        $this->assertStringContainsString("__('Check for Updates')", $blade);

        // Advanced selector defaults to main and warns on non-main choices.
        $this->assertStringContainsString("targetBranch: 'main'", $blade);
        $this->assertStringContainsString('git-target-branch', $blade);
        $this->assertStringContainsString('targetBranch !== defaultBranch', $blade);
        $this->assertStringContainsString('branch: this.targetBranch', $blade);

        // History reloads after pull so the HEAD badge cannot go stale.
        $pull = substr($blade, strpos($blade, 'async pullUpdates()'));
        $this->assertStringContainsString('await this.loadCommits()', substr($pull, 0, 3000));
    }
}
