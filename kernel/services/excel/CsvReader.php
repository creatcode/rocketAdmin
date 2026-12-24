<?php

namespace kernel\services\excel;

use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\Exception;

class CsvReader extends Csv
{
    /** 在编码转换和分隔符推断之后，拦截 fgetcsv 会静默改写的非标准引号。 */
    protected function inferSeparator(): void
    {
        parent::inferSeparator();
        if ($this->getEscapeCharacter() !== '') {
            return;
        }

        $start = ftell($this->fileHandle);
        $quote = $this->getEnclosure();
        $delimiter = $this->getDelimiter();
        $quoted = false;
        while (($line = fgets($this->fileHandle)) !== false) {
            $offset = 0;
            while (($pos = strpos($line, $quote, $offset)) !== false) {
                $offset = $pos + 1;
                if (!$quoted) {
                    if ($pos > 0 && $line[$pos - 1] !== $delimiter) {
                        throw new Exception('CSV 引号格式不正确，请使用双引号转义后重新导入');
                    }
                    $quoted = true;
                    continue;
                }
                $next = $line[$offset] ?? '';
                if ($next === $quote) {
                    ++$offset;
                    continue;
                }
                if ($next !== $delimiter && $next !== '' && $next !== "\r" && $next !== "\n") {
                    throw new Exception('CSV 引号后存在异常内容，请将旧式转义转换为双引号转义');
                }
                $quoted = false;
            }
        }
        if ($quoted || !feof($this->fileHandle) || fseek($this->fileHandle, $start) !== 0) {
            throw new Exception('CSV 引号未闭合或文件读取失败');
        }
    }
}
