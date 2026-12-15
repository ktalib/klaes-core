{{-- One signature slot on a survey plan's page (stage 2 Checked By / Passed By, 2026-12-02; stage 4 Surveyor-General,
     2026-12-15), inside the x-data="spSign(...)" of its stage. $slot, $slotLabel; $slotWho: who signs it. Signed at once
     with the signer's own password or email OTP (Land 12's Digital Signature Control check). --}}
<div class="sp-sig">
  <div class="sp-sig-h">{{ $slotLabel }} <span class="sp-sig-who">{{ $slotWho }}</span></div>
  <template x-if="slots.{{ $slot }}.signed">
    <div class="sp-sig-done">
      <img :src="slots.{{ $slot }}.image" alt="Signature">
      <div><b x-text="slots.{{ $slot }}.name"></b><small x-text="'Signed ' + slots.{{ $slot }}.at"></small></div>
      <button type="button" class="btn btn-secondary btn-sm" x-show="slots.{{ $slot }}.mine" @click="unsign('{{ $slot }}')"><i class="fas fa-eraser"></i> Take off</button>
    </div>
  </template>
  <template x-if="! slots.{{ $slot }}.signed">
    <div>
      <p class="sp-sig-wait" x-show="! slots.{{ $slot }}.can">Not signed yet.</p>
      <div x-show="slots.{{ $slot }}.can">
        <p class="sp-sig-warn" x-show="! hasImage">You have no signature image: add it in Digital Signature Control first.</p>
        <div x-show="hasImage && form.slot !== '{{ $slot }}'"><button type="button" class="btn btn-primary btn-sm" @click="openSign('{{ $slot }}')"><i class="fas fa-signature"></i> Sign as {{ $slotLabel }}</button></div>
        <div class="sp-sig-form" x-show="form.slot === '{{ $slot }}'">
          <div class="sp-method" role="radiogroup" aria-label="Confirm with">
            <label><input type="radio" value="password" x-model="form.method"><span>Password</span></label>
            <label><input type="radio" value="email" x-model="form.method"><span>Email OTP</span></label>
          </div>
          <input type="password" x-show="form.method === 'password'" x-model="form.password" placeholder="Your KLAES password" autocomplete="current-password" @keydown.enter.prevent="sign()">
          <div x-show="form.method === 'email'" style="display:flex;gap:6px;">
            <input type="text" x-model="form.otp" maxlength="6" placeholder="6-digit code" autocomplete="one-time-code" @keydown.enter.prevent="sign()">
            <button type="button" class="btn btn-secondary btn-sm" @click="sendOtp()" :disabled="form.busy">Send code</button>
          </div>
          <div style="display:flex;gap:6px;">
            <button type="button" class="btn btn-success btn-sm" @click="sign()" :disabled="form.busy"><i class="fas fa-check"></i> Verify and sign</button>
            <button type="button" class="btn btn-secondary btn-sm" @click="form.slot = null">Cancel</button>
          </div>
          <p class="sp-sig-msg" x-show="form.msg" x-text="form.msg"></p>
          <p class="sp-sig-err" x-show="form.err" x-text="form.err"></p>
        </div>
      </div>
    </div>
  </template>
</div>
