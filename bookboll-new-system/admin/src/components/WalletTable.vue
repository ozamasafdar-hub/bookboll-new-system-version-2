<template><div class="wallet-table-frame"><table><slot/></table></div></template>
<style scoped>
.wallet-table-frame{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:12px}
:deep(th),:deep(td){padding:12px 16px;border-bottom:1px solid var(--border);vertical-align:middle;text-align:left}
:deep(th){background:var(--bg);color:var(--text-muted);font-weight:500;white-space:nowrap}
:deep(td:first-child),:deep(th:first-child){padding-left:20px}
:deep(.number),:deep(.wa-number){text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
:deep(small){display:block;font-size:11px;color:var(--text-muted);margin-top:5px;line-height:1.45}
:deep(tbody tr:hover){background:var(--bg)}
@media(max-width:700px){table{min-width:690px}}
</style>
