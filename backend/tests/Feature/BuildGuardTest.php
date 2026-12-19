<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The build pipeline refuses to produce a customer build when a license binding point is removed. */
class BuildGuardTest extends TestCase
{
    protected function check(string $root): array
    {
        exec(PHP_BINARY.' '.escapeshellarg(base_path('../scripts/verify-license-guard.php')).' --root='.escapeshellarg($root).' 2>&1', $out, $code);

        return [$code, implode("\n", $out)];
    }

    public function test_repository_passes_the_build_time_check(): void
    {
        [$code, $out] = $this->check(base_path());
        $this->assertSame(0, $code, $out);
    }

    public function test_removed_guard_call_or_middleware_fails_the_build(): void
    {
        $tmp = storage_path('framework/testing/guard-'.uniqid());
        foreach (['app', 'bootstrap', 'routes'] as $dir) {
            File::copyDirectory(base_path($dir), "$tmp/$dir");
        }

        $sale = "$tmp/app/Services/SaleService.php";
        File::put($sale, preg_replace("/\\\$this->guard->require\\('sales'\\);/", '', File::get($sale), 1));
        $boot = "$tmp/bootstrap/app.php";
        File::put($boot, str_replace(', \App\Http\Middleware\VerifyLicense::class]', ']', File::get($boot)));

        [$code, $out] = $this->check($tmp);
        File::deleteDirectory($tmp);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("SaleService.php: checkout() must call the License Guard require('sales')", $out);
        $this->assertStringContainsString('VerifyLicense must be prepended', $out);
    }
}
