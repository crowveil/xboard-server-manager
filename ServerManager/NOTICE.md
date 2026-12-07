# 来源与许可

- 本插件：MIT，Copyright (c) 2026 crowveil，见 `LICENSE`。
- 界面 CSS 和管理控制台开放方式参考用户提供的 `xboard-friend-invite-main`，包含改编的 ConsoleAccess / NativeConfig，原作者 crowveil，MIT；原版权声明由本项目 `LICENSE` 保留。
- SSH 运行依赖：phpseclib/phpseclib 3.0.57、paragonie/constant_time_encoding。版本和提交见 `vendor/versions.json`，许可证在同目录的 `phpseclib-LICENSE` 与 `constant-time-LICENSE`。为避免和面板依赖冲突，发行包增加了插件私有命名空间前缀。
- PHP 8.2+ 已提供 random_bytes / random_int，运行包无需包含仅用于旧 PHP 的 paragonie/random_compat；原 Composer 依赖关系仍保留在源码锁文件中。
- Xboard-Node 不包含在安装 ZIP 中，首次需要时查询并下载上游最新稳定 Release，验证对应官方资产的 SHA-256。上游仓库及其自身许可证：[cedar2025/Xboard-Node](https://github.com/cedar2025/Xboard-Node)。
- XBoard 兼容性测试基线：[cedar2025/Xboard，d826a3b](https://github.com/cedar2025/Xboard/tree/d826a3b)。

## 程序来源与校验

- 版本查询：`https://api.github.com/repos/cedar2025/Xboard-Node/releases/latest`
- 资产名称：`xboard-node-linux-amd64` / `xboard-node-linux-arm64`
- 校验值来自此次查询的官方 Release 资产 digest。程序校验值随版本变化，不在插件中固定。
