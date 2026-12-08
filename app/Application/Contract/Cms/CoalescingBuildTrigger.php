<?php

declare(strict_types=1);

namespace App\Application\Contract\Cms;

/**
 * A build trigger that accepts a publish while another one of the site is in progress: it coalesces the publishes that
 * arrive during a build into the next build, and every publish of a batch gets the result of its build (the publisher,
 * ADR-0010 Decision 2). Without it, a publish waits until the one in progress has ended.
 */
interface CoalescingBuildTrigger extends BuildTrigger {}
