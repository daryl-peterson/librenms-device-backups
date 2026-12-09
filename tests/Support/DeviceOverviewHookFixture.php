<?php

namespace DRP\DeviceBackups\Tests\Support;

abstract class DeviceOverviewHookFixture {
    abstract public function authorize(UserFixture $user, DeviceFixture $device): bool;

    abstract public function data(DeviceFixture $device): array;
}
