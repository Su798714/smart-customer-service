/**
 * 统计可视化图表渲染（ECharts）。
 */
(function () {
    'use strict';
    if (typeof echarts === 'undefined' || !window.STATS) { return; }
    var S = window.STATS;

    var trend = echarts.init(document.getElementById('chartTrend'));
    trend.setOption({
        tooltip: { trigger: 'axis' },
        grid: { left: 40, right: 20, top: 30, bottom: 30 },
        xAxis: { type: 'category', data: S.trendLabels, boundaryGap: false },
        yAxis: { type: 'value', minInterval: 1 },
        series: [{
            name: '咨询次数', type: 'line', smooth: true, data: S.trendData,
            areaStyle: { opacity: 0.15 }, itemStyle: { color: '#4f7cff' }
        }]
    });

    var mode = echarts.init(document.getElementById('chartMode'));
    mode.setOption({
        tooltip: { trigger: 'item' },
        legend: { bottom: 0 },
        series: [{
            type: 'pie', radius: ['40%', '65%'], data: S.modeData,
            label: { formatter: '{b}: {c}' }
        }]
    });

    var cat = echarts.init(document.getElementById('chartCategory'));
    cat.setOption({
        tooltip: { trigger: 'axis' },
        grid: { left: 80, right: 20, top: 20, bottom: 30 },
        xAxis: { type: 'value', minInterval: 1 },
        yAxis: { type: 'category', data: S.catNames },
        series: [{ type: 'bar', data: S.catValues, itemStyle: { color: '#18b5a4' } }]
    });

    var kb = echarts.init(document.getElementById('chartKb'));
    kb.setOption({
        tooltip: { trigger: 'item' },
        legend: { bottom: 0 },
        series: [{
            type: 'pie', radius: '65%',
            data: [
                { name: '知识库命中', value: S.kbHits },
                { name: '大模型回答', value: S.llmAnswers }
            ]
        }]
    });

    var user = echarts.init(document.getElementById('chartUser'));
    user.setOption({
        tooltip: { trigger: 'axis' },
        grid: { left: 80, right: 20, top: 20, bottom: 30 },
        xAxis: { type: 'value', minInterval: 1 },
        yAxis: { type: 'category', data: S.userNames },
        series: [{ type: 'bar', data: S.userValues, itemStyle: { color: '#f5a623' } }]
    });

    window.addEventListener('resize', function () {
        [trend, mode, cat, kb, user].forEach(function (c) { c.resize(); });
    });
})();
