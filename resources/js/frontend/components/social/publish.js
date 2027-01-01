import { postWithChallenge } from '../../riskChallenge.js';
import { showSubmissionError } from '../../submission.js';
import { promptForVerification } from './verification.js';

export async function submitPublication(editor, type, body) {
    if (editor.final !== null || editor.retryAfter) return;
    editor.final = 'submit';
    let response;
    try {
        response = await postWithChallenge(editor, '/api/social/cards/publish/' + type, body);
    } catch (error) {
        if (!promptForVerification(error)) showSubmissionError(editor, error);
    }
    if (!response) {
        editor.final = null;
        return;
    }

    const held = response.status === 202;
    editor.final = held ? 'held' : 'success';
    await editor.$nextTick();
    const steps = editor.listItems;
    editor.changeSteps(steps[steps.length - 2], steps[steps.length - 1]);
    if (held) return;

    const id = response.data.data.id;
    window.Swal.fire({
        title: response.data.replayed ? '這篇投稿已收到' : '您成功送出投稿了！',
        html: `您的文章編號為 <a href="/cards/show/${id}">${id} (#${id.toString(36)})</a>。您可以前往<a href="/cards/review">群眾審核系統</a>參與投票。`,
        icon: 'success',
    });
}
