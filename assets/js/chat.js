/**
 * 智能客服前端交互脚本。
 */
(function () {
    'use strict';

    // ---------- 开始咨询表单 ----------
    var startForm = document.getElementById('startForm');
    if (startForm) {
        startForm.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var btn = document.getElementById('startBtn');
            btn.disabled = true;
            btn.textContent = '正在连接…';
            var mode = document.querySelector('input[name="mode"]:checked').value;
            var category = document.getElementById('category').value;
            var authorized = document.getElementById('authorized').checked;
            fetch('api.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'start', mode: mode, category: category, authorized: authorized
                })
            }).then(function (r) { return r.json(); })
              .then(function (res) {
                  if (res.ok) { window.location.reload(); }
                  else { alert(res.msg || '启动失败'); btn.disabled = false; btn.textContent = '🚀 开始咨询'; }
              })
              .catch(function () { alert('网络错误'); btn.disabled = false; btn.textContent = '🚀 开始咨询'; });
        });
    }

    // ---------- 聊天面板 ----------
    var panel = document.getElementById('chatPanel');
    if (!panel || !window.CHAT_STATE) { return; }

    var convId = CHAT_STATE.convId;
    var mode = CHAT_STATE.mode;
    var body = document.getElementById('chatBody');
    var input = document.getElementById('chatInput');
    var sendBtn = document.getElementById('sendBtn');
    var optionRow = document.getElementById('optionRow');
    var chatType = 'smart'; // 默认智能对话（带上下文）

    function api(action, data) {
        data = data || {};
        data.action = action;
        data.conv_id = convId;
        return fetch(CHAT_STATE.api, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data)
        }).then(function (r) { return r.json(); });
    }

    function escapeHtml(s) {
        var d = document.createElement('div');
        d.textContent = s;
        return d.innerHTML.replace(/\n/g, '<br>');
    }

    function addMessage(role, content, kbHit) {
        var wrap = document.createElement('div');
        var cls = role === 'user' ? 'msg-user' : (role === 'system' ? 'msg-system' : 'msg-bot');
        wrap.className = 'msg ' + cls;
        var bubble = document.createElement('div');
        bubble.className = 'msg-bubble';
        bubble.innerHTML = escapeHtml(content);
        wrap.appendChild(bubble);
        if (role === 'assistant' && kbHit) {
            var tag = document.createElement('div');
            tag.className = 'msg-tag';
            tag.textContent = '⚡ 知识库命中';
            wrap.appendChild(tag);
        }
        body.appendChild(wrap);
        body.scrollTop = body.scrollHeight;
    }

    function setBusy(busy) {
        if (sendBtn) {
            sendBtn.disabled = busy;
            sendBtn.textContent = busy ? '思考中…' : '发送';
        }
    }

    function renderOptions(options) {
        optionRow.innerHTML = '';
        if (options && options.length) {
            optionRow.style.display = 'flex';
            options.forEach(function (opt) {
                var b = document.createElement('button');
                b.className = 'btn btn-sm btn-outline option-btn';
                b.textContent = opt;
                b.addEventListener('click', function () {
                    optionRow.innerHTML = '';
                    optionRow.style.display = 'none';
                    addMessage('user', '我选择：' + opt, 0);
                    streamRequest({ action: 'select', option: opt }, function (options) {
                        renderOptions(options || []);
                    });
                });
                optionRow.appendChild(b);
            });
        } else {
            optionRow.style.display = 'none';
        }
    }

    // 打字中指示器（三个跳动圆点）
    function addTyping() {
        var wrap = document.createElement('div');
        wrap.className = 'msg msg-bot';
        var bubble = document.createElement('div');
        bubble.className = 'msg-bubble typing';
        bubble.innerHTML = '<span class="dot"></span><span class="dot"></span><span class="dot"></span>';
        wrap.appendChild(bubble);
        body.appendChild(wrap);
        body.scrollTop = body.scrollHeight;
        return {
            update: function (text) {
                bubble.classList.remove('typing');
                bubble.innerHTML = escapeHtml(text);
                body.scrollTop = body.scrollHeight;
            },
            remove: function () { wrap.remove(); }
        };
    }

    // 通用流式请求：SSE 实时输出大模型回答（对话咨询 / 信息选择共用）
    function streamRequest(body, onDone) {
        var typing = addTyping();
        setBusy(true);
        var buffer = '';
        var content = '';
        var kbHit = 0;
        var doneOptions = null;

        function finish() {
            setBusy(false);
            typing.remove();
            if (content) { addMessage('assistant', content, kbHit); }
            if (onDone) { onDone(doneOptions); }
        }

        body.conv_id = convId;
        fetch('stream.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        }).then(function (res) {
            if (!res.ok || !res.body) { throw new Error('HTTP ' + res.status); }
            var reader = res.body.getReader();
            var decoder = new TextDecoder('utf-8');

            function pump() {
                return reader.read().then(function (r) {
                    if (r.done) { finish(); return; }
                    buffer += decoder.decode(r.value, { stream: true });
                    var lines = buffer.split('\n');
                    buffer = lines.pop();
                    lines.forEach(function (line) {
                        line = line.trim();
                        if (line.indexOf('data:') !== 0) { return; }
                        var payload = line.slice(5).trim();
                        if (!payload) { return; }
                        var ev;
                        try { ev = JSON.parse(payload); } catch (e) { return; }
                        if (ev.type === 'delta') {
                            content += ev.content || '';
                            if (ev.kb_hit) { kbHit = 1; }
                            typing.update(content);
                        } else if (ev.type === 'done') {
                            if (ev.kb_hit) { kbHit = 1; }
                            if (ev.options) { doneOptions = ev.options; }
                        } else if (ev.type === 'error') {
                            content = '⚠ ' + ev.msg;
                            typing.update(content);
                        }
                    });
                    return pump();
                });
            }
            return pump();
        }).catch(function (err) {
            setBusy(false);
            typing.remove();
            addMessage('assistant', '⚠ 请求失败，请重试（' + err.message + '）', 0);
        });
    }

    // 对话咨询发送（流式）
    function streamSend(text) {
        streamRequest({ message: text, chat_type: chatType });
    }

    // 发送普通消息（仅对话咨询使用；信息选择通过点选选项作答）
    function sendText(text) {
        if (!text) { return; }
        addMessage('user', text, 0);
        streamSend(text);
    }

    function sendMessage() {
        var text = input.value.trim();
        if (!text) { return; }
        input.value = '';
        sendText(text);
    }

    if (sendBtn) { sendBtn.addEventListener('click', sendMessage); }
    if (input) {
        input.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' && !ev.shiftKey) { ev.preventDefault(); sendMessage(); }
        });
    }

    // ---------- 简单问答 / 智能对话 切换 + 快捷测试 ----------
    var toggle = document.getElementById('chatTypeToggle');
    var hint = document.getElementById('chatTypeHint');
    var qq = document.getElementById('quickQuestions');

    function renderQuickQuestions() {
        if (!qq || !CHAT_STATE.quickQuestions) { return; }
        qq.innerHTML = '';
        var label = chatType === 'simple' ? '简单问答' : '智能对话';
        var list = CHAT_STATE.quickQuestions[label];
        if (!list || !list.length) { return; }
        var lbl = document.createElement('span');
        lbl.className = 'qq-label';
        lbl.textContent = label + '测试：';
        qq.appendChild(lbl);
        list.forEach(function (q) {
            var c = document.createElement('button');
            c.className = 'qq-chip';
            c.type = 'button';
            c.textContent = q;
            c.addEventListener('click', function () { sendText(q); });
            qq.appendChild(c);
        });
    }

    if (toggle) {
        var hints = {
            simple: '简单问答：每个问题独立回答，不依赖上下文',
            smart: '智能对话：结合上下文语境连续交流'
        };
        var segBtns = toggle.querySelectorAll('.seg-btn');
        segBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                chatType = btn.getAttribute('data-type');
                segBtns.forEach(function (b) { b.classList.remove('active'); });
                btn.classList.add('active');
                if (hint) { hint.textContent = hints[chatType]; }
                renderQuickQuestions();
            });
        });
    }

    renderQuickQuestions(); // 初始渲染（默认「智能对话」）

    // 加载历史消息
    api('load').then(function (res) {
        if (!res.ok) { return; }
        (res.messages || []).forEach(function (m) {
            addMessage(m.role, m.content, m.kb_hit || 0);
        });
        if (mode === 'select') {
            renderOptions(res.options || []);
        }
    });

    // ---------- 结束会话（服务反馈调查弹窗） ----------
    var surveyModal = document.getElementById('surveyModal');
    function doEnd(solved) {
        surveyModal.style.display = 'none';
        setBusy(true);
        api('end', { solved: solved ? 1 : 0 }).then(function (res) {
            setBusy(false);
            if (res.ok) {
                // 后台异步生成智能摘要（sendBeacon 在页面卸载后仍会完成，不阻塞结束流程）
                try {
                    var blob = new Blob([JSON.stringify({ conv_id: convId })], { type: 'application/json' });
                    navigator.sendBeacon('summary.php', blob);
                } catch (e) { /* 忽略：摘要将保持占位内容 */ }
                window.location.reload(); // 立即回退到「开始新咨询」界面
            } else {
                addMessage('assistant', '⚠ ' + res.msg, 0);
            }
        }).catch(function () {
            setBusy(false);
            addMessage('assistant', '⚠ 结束会话失败，请重试', 0);
        });
    }
    document.getElementById('endBtn').addEventListener('click', function () {
        surveyModal.style.display = 'flex';
    });
    document.getElementById('surveyYes').addEventListener('click', function () { doEnd(true); });
    document.getElementById('surveyNo').addEventListener('click', function () { doEnd(false); });

    // ---------- 转人工客服 ----------
    var modal = document.getElementById('humanModal');
    document.getElementById('humanBtn').addEventListener('click', function () {
        modal.style.display = 'flex';
    });
    document.getElementById('cancelTicket').addEventListener('click', function () {
        modal.style.display = 'none';
    });
    document.getElementById('submitTicket').addEventListener('click', function () {
        var subject = document.getElementById('ticketSubject').value.trim();
        var desc = document.getElementById('ticketDesc').value.trim();
        if (!subject || !desc) { alert('请填写主题和描述'); return; }
        fetch(CHAT_STATE.ticketApi, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ subject: subject, description: desc, conv_id: convId })
        }).then(function (r) { return r.json(); })
          .then(function (res) {
              alert(res.msg || '已提交');
              if (res.ok) { modal.style.display = 'none'; }
          });
    });
})();
