{{-- resources/views/users/_form.blade.php --}}
<style>
    .user-save-button { display:inline-flex; align-items:center; justify-content:center; padding:.5rem 1rem; border:1px solid #854d0e; border-radius:.25rem; background-color:#a16207; color:#fff; font-weight:700; cursor:pointer; }
    .user-save-button:hover { background-color:#854d0e; color:#fff; }
    .user-save-button:focus-visible { outline:3px solid #a16207; outline-offset:2px; }
    .user-save-button:disabled { opacity:.6; cursor:not-allowed; }
</style>
@csrf
<div class="grid gap-4">
    <div>
        <label class="block text-sm font-medium">Nombre</label>
        <input name="name" value="{{ old('name', $user->name ?? '') }}" class="w-full border rounded p-2"/>
        @error('name')<p class="text-red-600 text-sm">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="block text-sm font-medium">Email</label>
        <input type="email" name="email" value="{{ old('email', $user->email ?? '') }}" class="w-full border rounded p-2"/>
        @error('email')<p class="text-red-600 text-sm">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="block text-sm font-medium">Rol</label>
        <select name="role" class="w-full border rounded p-2">
            <option value="admin" @selected(old('role', $user->role ?? '')==='admin')>Administrador</option>
            <option value="agent" @selected(old('role', $user->role ?? '')==='agent')>Agente</option>
        </select>
        @error('role')<p class="text-red-600 text-sm">{{ $message }}</p>@enderror
    </div>
    <div>
        <label class="block text-sm font-medium">Contraseña (opcional)</label>
        <input type="password" name="password" class="w-full border rounded p-2" placeholder="Mínimo 8 caracteres"/>
        @error('password')<p class="text-red-600 text-sm">{{ $message }}</p>@enderror
    </div>
</div>
<div class="mt-6">
    <button class="user-save-button">Guardar</button>
</div>
