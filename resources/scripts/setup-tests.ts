import '@testing-library/jest-dom/vitest';
import { afterAll } from 'vitest';
import { toast } from 'sonner';
import { classicSkins } from '@/themes/classic/skins';
import { registerSkins } from '@/themes/skins';

// The panel registers classic before its first render; components under test render without booting.
registerSkins('classic', classicSkins);

// sonner 关闭提示要走退出动画：先排一帧 rAF，再等 200ms 才把提示从状态里移除。用例跑完后
// 这些定时器才触发，此时 jsdom 已销毁，就会报 "window is not defined"。文件结束前留出动画
// 时间，环境销毁时就不会有等待中的 sonner 定时器。
afterAll(async () => {
    if (!toast.getHistory().length) {
        return;
    }

    toast.dismiss();

    // 一帧 rAF 加上 200ms 的移除延迟，余量留给繁忙的 CI。
    await new Promise((resolve) => setTimeout(resolve, 400));
});
