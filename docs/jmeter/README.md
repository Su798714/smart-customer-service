# Smart Customer Service · JMeter 接口基准测试

`smart-customer-service-knowledge-qa.jmx` 是 JMeter 5.6.x 测试计划，覆盖：

1. `POST /login.php` 登录并保存 Session Cookie；
2. `POST /chat/api.php` 开始会话，用 JSON Extractor 提取 `conv_id`；
3. `POST /chat/api.php` 发送“如何重置密码？”，断言 HTTP 200、`ok=true`、`kb_hit=1`（只命中本地知识库，不调用付费大模型）；

所有线程共用一个线程组的 Cookie 管理器，但每个线程各自维护 Cookie。默认 5 线程、1 秒内启动、每线程 1 次迭代。若要继续结束会话或测试 SSE，可在此计划上扩展。

## 使用

1. GUI：打开 JMeter → 文件 → 打开本文件，确认「用户定义的变量」中 `host=127.0.0.1`、`port=8099`；若部署在 MAMP 子目录，把各 HTTP 请求 Path 前加 `/smart-customer-service` 或按实际修改。
2. 命令行：

```bash
jmeter -n -t docs/jmeter/smart-customer-service-knowledge-qa.jmx -l result.jtl -e -o report
```

3. 在「聚合报告」查看样本数、平均响应、错误率；`result.jtl` 可用 Excel/Python 做二次统计。PHP 内置服务器为开发用途，吞吐量结果不能当生产容量结论，只用于验证接口在并发下功能正确、无异常。

> 说明：本机改造环境未安装 Java/JMeter，因此本计划进行了 XML 结构与请求参数对照检查，但未在本机实际执行；实际执行结果应写入自己的测试报告。自动化回归以 `tests/run.php` 和 `tests/http_smoke.php` 的实际运行结果为准。
