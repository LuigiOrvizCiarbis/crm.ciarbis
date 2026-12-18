<?php

namespace App\Policies;

use App\Models\Conversation;
use App\Models\User;
use App\Policies\Concerns\ChecksBranchAccess;

class ConversationPolicy
{
    use ChecksBranchAccess;

    public function viewAny(User $user): bool
    {
        return $user->can('conversations.view_any')
            || $user->can('conversations.view_assigned');
    }

    public function view(User $user, Conversation $conversation): bool
    {
        if (! $this->passesBranchCheck($user, $conversation)) {
            return false;
        }

        if ($user->can('conversations.view_any')) {
            return true;
        }

        if (! $user->can('conversations.view_assigned')) {
            return false;
        }

        return $user->seesChannel((int) $conversation->channel_id);
    }

    public function update(User $user, Conversation $conversation): bool
    {
        return $user->can('conversations.update') && $this->canTouch($user, $conversation);
    }

    public function delete(User $user, Conversation $conversation): bool
    {
        return $user->can('conversations.delete') && $this->canTouch($user, $conversation);
    }

    public function assign(User $user, Conversation $conversation): bool
    {
        return $user->can('conversations.assign') && $this->canTouch($user, $conversation);
    }

    public function changeStage(User $user, Conversation $conversation): bool
    {
        return $user->can('conversations.change_stage') && $this->canTouch($user, $conversation);
    }

    public function sendMessage(User $user, Conversation $conversation): bool
    {
        return $user->can('conversations.send_message') && $this->canTouch($user, $conversation);
    }

    private function canTouch(User $user, Conversation $conversation): bool
    {
        if (! $this->passesBranchCheck($user, $conversation)) {
            return false;
        }

        return $user->seesChannel((int) $conversation->channel_id);
    }
}
