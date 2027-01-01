<template>
  <div>
    <!-- 主要留言元件 -->
    <div class="content py-2">
      <div class="inputGroup">
        <img
          :src="picture"
          class="rounded mx-auto text-left"
          style="height: 64px"
        />
        <div style="font-size: 18px; display: inline-block">
          <p class="mb-0 ml-2">{{ name }} 留下您的回覆：</p>
        </div>
        <textarea
          class="form-control cards-editor mt-2"
          rows="3"
          minlength="6"
          maxlength="4096"
          required
          v-model="comments"
          placeholder="你在想什麼？"
        ></textarea>
      </div>
      <div class="buttons text-right my-2">
        <button
          class="btn btn-info btn-lg"
          @click="submit()"
          :disabled="comments.trim().length < 6 || status === 'submit' || retryAfter > 0"
        >
          <div v-if="retryAfter">{{ retryAfter }} 秒後可重試</div>
          <div v-else-if="status === 'wait'">送出</div>
          <div v-else>
            <span
              class="spinner-border spinner-border-sm"
              role="status"
              aria-hidden="true"
            ></span>
            <span class="sr-only">Loading...</span>
          </div>
        </button>
      </div>
    </div>

    <div class="media" v-for="c in comment" :key="c.id">
      <img
        class="rounded mr-2"
        style="width: 48px; height: 48px"
        :src="c.user_avatar"
        :alt="c.user_name"
      />
      <div class="media-body">
        <div style="display: flow-root">
          <h5 class="float-left mt-0">{{ c.user_name }}</h5>
          <p class="float-right mt-0">{{ c.created_at }}</p>
        </div>
        <UserText :text="c.content" />
      </div>
    </div>
  </div>
</template>

<script>
import { promptForVerification } from "./verification";
import { postWithChallenge } from "../../riskChallenge.js";
import { showSubmissionError, stopCountdown } from "../../submission.js";
import UserText from "./UserText.vue";

export default {
  name: "CommentsReply",
  components: { UserText },
  props: {
    cid: {
      type: Number,
      required: true,
    },
    picture: {
      type: String,
      required: true,
    },
    name: {
      type: String,
      required: true,
    },
  },
  data() {
    return {
      comments: "",
      comment: [],
      status: "wait",
      retryAfter: 0,
    };
  },
  beforeUnmount() {
    stopCountdown(this);
  },
  methods: {
    async submit() {
      if (this.status !== "wait" || this.retryAfter) return;
      const comments = this.comments;
      this.status = "submit";
      try {
        const response = await postWithChallenge(this, `/api/social/cards/${this.cid}/comments`, { comments });
        if (!response) return;
        if (this.comments === comments) this.comments = "";
        if (response.status === 202) {
          Swal.fire({
            icon: "info",
            title: "留言待審",
            text: "已送交人工複核，通過前不會公開。",
            confirmButtonText: "知道了",
          });
        } else if (!this.comment.some(item => item.id === response.data.data.id)) {
          this.comment.unshift(response.data.data);
        }
      } catch (error) {
        if (!promptForVerification(error)) showSubmissionError(this, error);
      } finally {
        this.status = "wait";
      }
    },
  },
};
</script>

<style scoped>
.media-body {
  min-width: 0;
  overflow-wrap: anywhere;
}
</style>
