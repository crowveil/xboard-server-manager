# XBoard Server Manager

Server Manager 0.2.2 让 XBoard 管理员在一个控制台接入自有 SSH 服务器或购买独角鲸云容器，部署 Xboard-Node，并按位置管理客户端收到的节点。例如「新加坡 01」可以提供「新加坡 01A」和「新加坡 01B」两个节点。以后换承载机时，可以沿用这些节点的名称、ID 和权限组。

本版针对 XBoard `cedar2025/Xboard@d826a3b` 构建。维护范围为当前插件版本的安装与运行，历史版本的升级和数据迁移由使用者自行处理。[XBoard 基线提交](https://github.com/cedar2025/Xboard/commit/d826a3b32f73bde24acce2a3ab033c6538ce121d)

## 第一次使用

1. 在 XBoard 的插件管理中上传安装包 `ServerManager-0.2.2.zip` 并启用，复制插件配置里的管理控制台地址，用同域管理员账号打开。
2. 在「设置与诊断」设置面板 HTTPS 地址和默认权限组。在「部署模板」准备一组节点，选好协议和内部监听端口。
3. 在「节点部署 → 部署节点」创建位置，选择承载机、节点组合及适合内存的运行模板。购买独角鲸套餐时，可先输入商家优惠码并核对折后报价，再点「购买套餐并部署」。换机购买新套餐时也可使用优惠码。
4. 在「位置清单 → 更多操作」核对心跳、监听和订阅入口，再用属于该权限组的客户端更新订阅并连接一次。

部署步骤、证书私钥的保存位置和本版构建信息分别见[管理员教程](ServerManager/README.md)、[证书挂载、绑定与续期](ServerManager/docs/certificates.md)和[本版说明](docs/releases/v0.2.2.md)。

## 日常操作入口

| 你要做什么                                        | 控制台入口                           |
| ------------------------------------------------- | ------------------------------------ |
| 给同一位置换服务器、换协议组合或调整运行内存参数  | 节点部署 → 位置清单 → 更多操作       |
| 改变客户端订阅中位置的先后                        | 节点部署 → 位置清单 → 调整位置顺序   |
| 查看近期容器负载、选择适合的运行模板              | 节点部署 → 位置清单 → 更多操作       |
| 卸载旧 SSH 上的程序，或从 XBoard 移除其服务器登记 | 节点部署 → 全部承载机 → 自有 SSH     |
| 查看换下的独角鲸实例及其清理状态                  | 节点部署 → 全部承载机                |
| 重新绑定保留的独角鲸旧机，选择是否删除换下的云机  | 节点部署 → 全部承载机 → 切回旧机     |
| 开关独角鲸离线自动重启                            | 设置与诊断 → 部署与云凭据 → 修改设置 |
| 查购买、换机、退款或部署为何停在某一步            | 设置与诊断 → 任务与对账 → 查看任务   |

**独角鲸离线自动重启默认开启。** 连续两次常规巡检发现心跳过期且 SSH 无法建立连接时，插件会核实实例仍在运行及其订单和端口转发，再请求独角鲸重启当前容器。同一次离线最多提交一次，两次请求至少相隔 30 分钟。

旧机恢复后可直接切回，沿用当前位置的节点和运行参数。默认保留换下的机器。选择删除时请核对服务器编号，只有旧机通过接管检查后才会清理换下的实例。**即使退款为零也删除**需要单独勾选，删除后数据无法恢复。

## 开发与验证

在源码根目录使用 PHP 8.3、Composer、Node.js 22、npm 和 Python 3。PHP 测试使用 SQLite。PHPUnit 在隔离的面板模型和模拟 SSH、云订单上验证部署、换机、证书和恢复；前端分别使用 DOM 测试和 Chromium 验证控制台操作。

```sh
composer install
npm ci
composer format:check
npm run format:check
python3 tools/build.py --check
composer test
python3 tools/vendor.py
npm test
python3 -m unittest discover -s tests -p test_publish.py
npx playwright install chromium
npm run test:browser
python3 tools/build.py --package
```

`tools/vendor.py` 核验随包 SSH 库的版本记录和命名空间隔离。`tools/build.py --package` 在 `dist/<版本>/` 生成安装 ZIP、源码 ZIP 和校验文件。GitHub Actions 构建后从安装 ZIP 解压 `ServerManager/`，以包内代码验证全新建表、位置部署、模板切换、换机、移除闲置登记和证书续期。浏览器环境及各项命令见 [Tests 工作流](.github/workflows/test.yml)。

发布者请参阅[发布流程](docs/publishing.md)。第三方来源与许可证见[许可说明](NOTICE.md)。
