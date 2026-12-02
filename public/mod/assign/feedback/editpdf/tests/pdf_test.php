<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace assignfeedback_editpdf;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Unit tests for pdf class.
 *
 * @package    assignfeedback_editpdf
 * @category   test
 * @copyright  2026 Jayce Birrell
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(pdf::class)]
final class pdf_test extends \advanced_testcase {
    /**
     * Call the private run_gs method via reflection.
     *
     * @param array $command Argument array (executable first).
     * @param string $filename
     * @param array $output
     * @return void
     */
    private function run_gs(array $command, string $filename = '', array &$output = []): void {
        $method = new \ReflectionMethod(pdf::class, 'run_gs');
        $args = [$command, $filename, &$output];
        $method->invokeArgs(null, $args);
    }

    /**
     * Test that run_gs throws a moodle_exception when the process exceeds the timeout.
     */
    public function test_run_gs_timeout(): void {
        $this->resetAfterTest();
        set_config('gs_timeout', 1, 'assignfeedback_editpdf');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('The PDF renderer timed out');
        $this->run_gs([PHP_BINARY, '-r', 'sleep(10);'], '/tmp/test.pdf');
    }

    /**
     * Test that run_gs completes without exception when gs_timeout is disabled.
     */
    public function test_run_gs_no_timeout_when_disabled(): void {
        $this->resetAfterTest();
        set_config('gs_timeout', 0, 'assignfeedback_editpdf');

        $output = ['unchanged'];
        $this->run_gs([PHP_BINARY, '-r', 'exit(0);'], '', $output);
        $this->assertSame([], $output);
    }

    /**
     * Test that run_gs captures stdout output correctly.
     */
    public function test_run_gs_captures_stdout(): void {
        $this->resetAfterTest();
        set_config('gs_timeout', 0, 'assignfeedback_editpdf');

        $output = [];
        $this->run_gs([PHP_BINARY, '-r', 'echo "line1\nline2\n";'], '', $output);
        $this->assertCount(2, $output);
        $this->assertSame('line1', $output[0]);
        $this->assertSame('line2', $output[1]);
    }

    /**
     * Test that run_gs throws an exception for a non-zero exit code.
     */
    public function test_run_gs_nonzero_exit_code(): void {
        $this->resetAfterTest();
        set_config('gs_timeout', 0, 'assignfeedback_editpdf');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('The PDF renderer failed');
        $this->run_gs([PHP_BINARY, '-r', 'exit(1);'], '/tmp/test.pdf');
    }

    /**
     * Test that large output on both streams does not deadlock, even with the timeout disabled.
     */
    public function test_run_gs_large_output_does_not_block(): void {
        $this->resetAfterTest();
        set_config('gs_timeout', 0, 'assignfeedback_editpdf');

        $output = [];
        $code = 'fwrite(STDERR, str_repeat("e", 300000)); echo str_repeat("o", 300000), "\nlast\n";';
        $this->run_gs([PHP_BINARY, '-r', $code], '', $output);
        $this->assertCount(2, $output);
        $this->assertSame('last', $output[1]);
    }

    /**
     * Test that arguments are passed verbatim, with no shell interpreting spaces, quotes or metacharacters.
     */
    public function test_run_gs_arguments_are_not_shell_interpreted(): void {
        $this->resetAfterTest();
        set_config('gs_timeout', 0, 'assignfeedback_editpdf');

        $argument = 'my file "x" $HOME; $(id) *.pdf';
        $output = [];
        $this->run_gs([PHP_BINARY, '-r', 'echo $argv[1];', '--', $argument], '', $output);
        $this->assertSame([$argument], $output);
    }

    /**
     * Test that a process ignoring SIGTERM is still killed (SIGKILL escalation) after the grace period.
     */
    public function test_run_gs_timeout_kills_process_ignoring_sigterm(): void {
        global $CFG;

        if ($CFG->ostype === 'WINDOWS') {
            $this->markTestSkipped('POSIX signals are not available on Windows.');
        }
        $this->resetAfterTest();
        set_config('gs_timeout', 1, 'assignfeedback_editpdf');

        // The ignored SIGTERM disposition is inherited by the exec'd sleep.
        $command = ['sh', '-c', 'trap "" TERM; exec sleep 60'];
        $start = hrtime(true);
        try {
            $this->run_gs($command, '/tmp/test.pdf');
            $this->fail('Expected a timeout exception.');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('The PDF renderer timed out', $e->getMessage());
        }
        $elapsed = (hrtime(true) - $start) / 1e9;
        $this->assertGreaterThanOrEqual(pdf::GS_TERMINATE_GRACE, $elapsed);
        $this->assertLessThan(60, $elapsed);
    }

    /**
     * Build a pdf whose renderer always times out.
     *
     * @return pdf
     */
    private function get_timing_out_pdf(): pdf {
        return new class extends pdf {
            /** @var string Folder where the partial image is left; nothing is left when empty. */
            public static string $folder = '';

            #[\Override]
            protected static function run_gs(array $command, string $filename, array &$output = []): void {
                if (self::$folder !== '') {
                    // Mimic a killed renderer leaving a partial image behind.
                    touch(self::$folder . '/' . self::IMAGE_PAGE . '1.png');
                }
                throw new \moodle_exception('errorgstimeout', 'assignfeedback_editpdf', '', ['timeout' => 1, 'file' => $filename]);
            }
        };
    }

    /**
     * A render timeout gives error images, or throws without touching any when asked to.
     */
    public function test_get_images_renderer_timeout(): void {
        // Error images are rendered with the real Ghostscript.
        if (pdf::test_gs_path(false)->status !== pdf::GSPATH_OK) {
            $this->markTestSkipped('Ghostscript not setup');
        }
        $this->resetAfterTest();
        $pdf = $this->get_timing_out_pdf();
        $folder = make_request_directory();
        $pdf::$folder = $folder;
        $pdf->set_image_folder($folder);
        $pdf->set_pdf('/tmp/test.pdf', 2);

        $images = $pdf->get_images();
        $this->assertCount(2, $images);
        $this->assertDebuggingCalled();
        // The empty partial image must not be used as a page.
        foreach ($images as $image) {
            $this->assertGreaterThan(0, filesize($folder . '/' . $image));
        }

        $pdf->set_throw_on_renderer_error();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('timed out');
        $pdf->get_images();
    }

    /**
     * A timeout while normalising must be rethrown, not reported as an incompatible file.
     */
    public function test_ensure_pdf_file_compatible_rethrows_timeout(): void {
        $this->resetAfterTest();
        $class = get_class($this->get_timing_out_pdf());
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('timed out');
        $class::ensure_pdf_file_compatible('/tmp/test.pdf');
    }
}
