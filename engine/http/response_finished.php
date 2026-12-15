<?php

namespace MUCRM\engine\http;

/**
 * The response finished (redirect, json(), abort()...) on a request run inside
 * PHPUnit (testing\test_case). On a real request the kernel stops the script
 * with exit; in a test the process is PHPUnit's, so the kernel throws this error
 * and test_case catches it to build the response.
 *
 * It is an \Error, not an \Exception: a catch (\Exception $e) in the app does not swallow it.
 */
final class response_finished extends \Error
{
}
