<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/Validator.php';

final class ValidateStructureTest extends TestCaseSymconValidation
{
    public function testValidateStructure(): void
    {
        $root = dirname(__DIR__);
        $this->validateLibrary($root);
        $this->validateModule($root . '/MosquittoBroker');
        $this->validateModule($root . '/Mqtt5Client');
        $this->validateModule($root . '/Mqtt5Socket');
    }
}
