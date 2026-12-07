# 节点证书

ServerManager 读取 XBoard 运行环境内的证书链和私钥，按显式绑定同步到组合模板和原生节点。证书可以由任意工具签发和续期。

## 挂载证书目录

在宿主机准备一个专门给节点使用的证书目录。例如将一份证书保存为 `/opt/xboard-certs/example/fullchain.pem` 和 `/opt/xboard-certs/example/privkey.pem`。在已有 XBoard Compose 服务的 `volumes` 中追加以下一行，保留其他挂载：

```yaml
volumes:
  - /opt/xboard-certs:/certificates:ro
```

如果 Web 和计划任务在不同容器中运行，请在两者中挂载相同目录，使用相同的容器内路径。给运行 XBoard 的用户读取这两份文件和遍历上级目录的权限。挂载整个目录，续期工具即可通过替换文件发布新证书。使用软链接时，链接的实际目标也须在容器内可读且位于允许的证书来源目录中。

## 登记与绑定

1. 在控制台打开「节点证书」，登记证书名称、节点使用的 SNI 和证书所在子目录。默认来源目录是 `/certificates`，例如子目录 `example` 对应 `/certificates/example/fullchain.pem` 和 `/certificates/example/privkey.pem`。使用其他目录或文件名时，在允许的来源目录中登记实际路径。
2. 为已有节点明确选择并绑定证书。需要让以后部署的节点使用这份证书时，在组合模板的相应条目中选择它。
3. 保持 XBoard 计划任务运行。ServerManager 每 5 分钟核对已登记的文件，将变更写入已关联的模板和节点。管理员也可以在证书页立即检查，或在运行 XBoard 的容器中执行：

```sh
php artisan server-manager:refresh-certificates
```

## 续期与存储

续期工具将新的证书链与对应私钥写到相同路径即可。ServerManager 检查 PEM 和密钥配对。文件缺失、不可读或不匹配时保留面板原有配置，下次定时检查会重试。证书申请、域名与信任链验证由签发和部署方负责。

插件用证书链和私钥的文件内容计算 SHA-256。关联对象全部成功同步到面板后才更新成功摘要，部分失败会在下次检查时重试。人工修改了托管 SNI、证书、私钥或机器绑定时，插件保留改动并报告冲突。请核对节点后选择重新绑定或解除绑定。原生节点通过 XBoard 配置通知接收更新。控制台记录的是面板的处理结果，验收运行中的证书可使用客户端握手。

| 位置                                               | 保存的内容与用途                                                                                                  |
| -------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------- |
| 宿主机证书目录                                     | 续期工具维护证书链和私钥 PEM。XBoard 通过只读挂载读取这两份源文件。                                               |
| 插件证书表 `server_manager_certificates.payload`   | 保存证书链和私钥的完整内容、来源路径、版本及同步摘要。插件使用 XBoard 的 `APP_KEY` 加密此记录，供绑定和刷新使用。 |
| 组合模板表 `server_manager_node_templates.payload` | 已绑定条目的部署配置包含证书链和私钥。整个模板使用同一 `APP_KEY` 加密，供后续创建节点使用。                       |
| XBoard 节点表 `v2_server.cert_config`              | 已绑定节点的原生配置含完整证书链和私钥，供节点获取并应用。在本版测试基线中，XBoard 将该字段作为普通 JSON 保存。   |

能读取原生节点表或其数据库备份的人可以取得节点私钥。请将数据库和备份按私钥同等保护，限制证书目录的读取权限，并另行安全备份原 `APP_KEY`，以便恢复插件的加密记录。

## 协议与字段

证书选择器按协议及 TLS 模式显示：HY、TUIC、AnyTLS 使用 `protocol_settings.tls.server_name`；VMess、VLESS、Trojan、SOCKS、HTTP、Naive 开启普通 TLS 时使用 `protocol_settings.tls_settings.server_name`。Reality、未开启 TLS 的协议和不使用 TLS 证书的协议不显示选择器。

证书写入原生字段：

```json
{
  "cert_config": {
    "cert_mode": "content",
    "cert_content": "完整证书链 PEM",
    "key_content": "私钥 PEM"
  }
}
```

支持范围由节点内核限制决定：TUIC 需要版本 5；Xray 仅允许 VMess、VLESS、Trojan 和 Hysteria 2 的证书部署。SOCKS 的 TLS 字段可以编辑，但由于已验证节点内核没有应用该 TLS 配置，插件会拒绝其证书部署。证书管理不负责打开 UDP 端口、配置 NAT 或证明代理流量可用。

组合模板关联只作用于之后创建的节点。已有节点请在证书页明确关联，后续刷新才会更新；不会按相同 SNI 自动扫描接管。手动更改受管 SNI 或证书后，需重新关联或解除关联。

本文适用于当前插件版本。历史版本的升级和数据迁移由使用者自行处理。
