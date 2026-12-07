<?php

namespace Plugin\ServerManager\Commands;

use Illuminate\Console\Command;
use Plugin\ServerManager\Services\{Certificates, Settings};

final class RefreshCertificates extends Command
{
    protected $signature = 'server-manager:refresh-certificates';
    protected $description = '检查证书源文件并同步到已关联的模板和节点';

    public function handle(): int
    {
        if (!Settings::enabled()) {
            return self::SUCCESS;
        }
        $result = Certificates::refreshAll();
        $this->info(sprintf(
            '证书检查 %d 份，更新 %d 份，无变化 %d 份，失败 %d 份。更新节点 %d 个。',
            $result['checked'],
            $result['updated'],
            $result['unchanged'],
            $result['failed'],
            $result['updated_nodes'],
        ));
        foreach ($result['errors'] as $error) {
            $this->error($error['id'] . ' ' . $error['error']);
        }
        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
