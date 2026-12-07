<?php

namespace Plugin\ServerManager\Transport;

require_once __DIR__ . '/autoload.php';
use Plugin\ServerManager\Vendor\phpseclib3\Net\SSH2;
use Plugin\ServerManager\Services\Failure;

final class InputSSH extends SSH2
{
    /** Send bytes on stdin, never as shell arguments or environment visible in ps. */
    public function input(string $command, mixed $input, int $maxOutput = 16384): string
    {
        if (!$this->exec($command, false)) {
            throw new Failure('无法建立 SSH 执行通道', 422, 'ssh');
        }
        if (is_resource($input)) {
            while (!feof($input)) {
                $chunk = fread($input, 32768);
                if ($chunk === false) {
                    throw new Failure('读取上传文件失败');
                }
                if ($chunk !== '') {
                    $this->write($chunk, self::CHANNEL_EXEC);
                }
            }
        } else {
            $this->write((string) $input, self::CHANNEL_EXEC);
        }
        $this->send_binary_packet(pack('CN', 96, $this->server_channels[self::CHANNEL_EXEC]));
        $output = '';
        while (true) {
            $chunk = $this->get_channel_packet(self::CHANNEL_EXEC);
            if ($chunk === true) {
                break;
            }
            if ($chunk === false) {
                throw new Failure('SSH 执行超时或连接中断', 422, 'ssh');
            }
            if (strlen($output) < $maxOutput) {
                $output .= substr($chunk, 0, $maxOutput - strlen($output));
            }
        }
        if ($this->isTimeout()) {
            throw new Failure('SSH 执行超时', 422, 'ssh');
        }
        if ($this->getExitStatus() !== 0) {
            $map = [
              'PROC' => '目标没有挂载 procfs，无法可靠检查进程',
              'UNMANAGED' => '检测到其他目录运行的 xboard-node，请先停止旧安装再接入',
              'FOREIGN' => '目标目录已有其他安装，未覆盖',
              'SYMLINK' => '目标目录含符号链接，已停止操作',
              'LOCKED' => '远端部署正在进行，稍后重试',
              'OWNER' => '远端所有权标记不匹配',
              'TOOLS' => '目标缺少 sh、base64、sha256sum 或 readlink',
              'ARCH' => '目标 CPU 架构不受支持',
              'PROCESS' => '进程启动失败；可在目标目录查看 node.log',
              'CHECKSUM' => '上传文件校验失败',
              'STOP' => '无法停止已托管进程',
              'CONFIG' => '远端配置不完整',
              'PRIVILEGE' => '需要 root 或免密 sudo',
              'DISK' => '目标磁盘空间不足',
              'PENDING_UPGRADE' => '发现未完成的程序升级，请先恢复旧版本',
            ];
            preg_match('/SM_ERROR:([A-Z_]+)/', $output, $m);
            if (($m[1] ?? '') === 'EGRESS_TOOLS_MISSING') {
                throw new Failure('远端缺少出口查询所需的 curl 或 CA 证书包', 422, 'EGRESS_TOOLS_MISSING');
            }
            if (($m[1] ?? '') === 'EGRESS_INSTALL_FAILED') {
                throw new Failure('Alpine 安装出口查询依赖失败，请检查 apk 软件源与写入权限', 502, 'EGRESS_INSTALL_FAILED');
            }
            $reason = $map[$m[1] ?? ''] ?? '远端步骤失败；请检查权限、磁盘与目标环境';
            throw new Failure(
                $reason,
                422,
                'remote',
                'exit=' .
                var_export($this->getExitStatus(), true) .
                '\n' .
                mb_substr($output . '\n' . $this->getStdError(), 0, 12000),
            );
        }
        return $output;
    }
}
