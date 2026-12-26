<?php

namespace MUCRM\engine\http;

/**
 * Ends a request in a test (testing\test_case) after a redirect, json(), abort()... On a real
 * request the kernel calls exit. In a test, exit would end PHPUnit, so the kernel throws this
 * instead and test_case catches it to read the response.
 *
 * It extends \Error, not \Exception, so a catch (\Exception $e) in the app does not catch it.
 */
final class response_finished extends \Error
{
}
