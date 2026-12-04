// Unlocks "Finish video lesson" once an embedded YouTube or Vimeo player reports that the video ended
// (YouTube: state 0 on its widget channel; Vimeo's message API names the event "finish").
// The checkbox in the markup stays as the fallback when the player cannot be reached or fails.
const PLAYER_ORIGINS = {
    youtube: ['https://www.youtube-nocookie.com', 'https://www.youtube.com'],
    vimeo: ['https://player.vimeo.com'],
};

for (const form of document.querySelectorAll('[data-video-finish]')) {
    const provider = form.dataset.videoFinish;
    const frame = document.querySelector(`iframe[data-video-player="${provider}"]`);
    if (!PLAYER_ORIGINS[provider] || !frame) continue;

    const confirm = form.querySelector('[data-video-confirm]');
    const checkbox = confirm.querySelector('input');
    const button = form.querySelector('[data-video-finish-button]');
    const status = form.querySelector('[data-video-status]');
    const playerOrigin = new URL(frame.src).origin;
    let connected = false;
    let finished = false;

    confirm.hidden = true;
    button.disabled = true;
    status.hidden = false;

    const fallBack = (message) => {
        if (finished) return;
        confirm.hidden = false;
        button.disabled = false;
        status.textContent = message;
    };
    const finish = () => {
        finished = true;
        confirm.hidden = true;
        checkbox.checked = true;
        button.disabled = false;
        status.textContent = 'Video finished. You can now finish this lesson.';
    };
    const send = (message) => frame.contentWindow?.postMessage(JSON.stringify(message), playerOrigin);
    const subscribe = () => {
        if (provider === 'youtube') {
            send({ event: 'listening', id: 'chemtrack', channel: 'widget' });
            send({ event: 'command', func: 'addEventListener', args: ['onStateChange'], id: 'chemtrack', channel: 'widget' });
        } else {
            send({ method: 'addEventListener', value: 'finish' });
            send({ method: 'addEventListener', value: 'error' });
        }
    };

    // The player may not be listening yet, so ask again until it answers.
    let attempts = 0;
    const handshake = () => {
        if (connected || attempts++ > 15) return;
        subscribe();
        setTimeout(handshake, 1000);
    };
    frame.addEventListener('load', () => { attempts = 0; handshake(); });
    handshake();

    window.addEventListener('message', (event) => {
        if (event.source !== frame.contentWindow || !PLAYER_ORIGINS[provider].includes(event.origin)) return;
        let data;
        try {
            data = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
        } catch {
            return;
        }
        if (!data || typeof data !== 'object') return;
        if (!connected) {
            connected = true;
            if (provider === 'vimeo') subscribe();
        }
        const ended = provider === 'youtube'
            ? (data.event === 'onStateChange' && data.info === 0) || (data.event === 'infoDelivery' && data.info?.playerState === 0)
            : data.event === 'finish' || data.event === 'ended';
        if (ended) finish();
        if (data.event === (provider === 'youtube' ? 'onError' : 'error')) {
            fallBack('The video could not play here. Watch it in a new tab, then tick the box.');
        }
    });

    setTimeout(() => {
        if (!connected) fallBack('Tick the box when you have finished the video.');
    }, 20000);
}
