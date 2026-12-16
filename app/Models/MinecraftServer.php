<?php

namespace App\Models;

use App\enums\MinecraftServerStatus;
use App\Events\MinecraftServerStatusChanged;
use App\Events\MinecraftServerUpdated;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Builder;

class MinecraftServer extends Model
{
    use HasFactory;

    public const MORPH_TYPE = 'minecraft';

    protected $fillable = [
        'server_name',
        'level_name',
        'motd',
        'difficulty',
        'minecraft_version_id',
        'force_gamemode',
        'allow_flight',
        'status',
        'last_error',
        'operation_id',
        'seed',
        'online_mode',
        'started_at',
        'last_started_at'
    ];
    
    protected $guarded = ['id', 'owner_id'];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'operation_id',
        'last_error'
    ];

    protected $casts = [
        'force_gamemode' => 'boolean',
        'allow_flight' => 'boolean',
        'difficulty' => 'integer',
        'minecraft_server_id' => 'integer',
        'status' => MinecraftServerStatus::class,
        'online_mode' => 'boolean',
        'started_at' => 'datetime',
        'last_started_at' => 'datetime'
    ];

    protected static function booted()
    {
        static::updated(function (MinecraftServer $server) {
            MinecraftServerUpdated::dispatch($server);
        });
    }

    public function owner() 
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function admins()
    {
        return $this->belongsToMany(User::class, 'minecraft_server_admins');
    }

    public function whitelist()
    {
        return $this->hasMany(MinecraftWhitelist::class);
    }

    public function operators()
    {
        return $this->hasMany(MinecraftOperator::class);
    }

    public function version()
    {
        return $this->belongsTo(MinecraftVersion::class, 'minecraft_version_id');
    }

    public function executionSlot(): MorphOne
    {
        return $this->morphOne(
            ExecutionSlot::class,
            'server'
        );
    }

    /**
     * Used to centralize status changes on Minecraft Servers and to guarantee the correct dispatch of its event,
     * it expects to be run inside a database transaction
     * @param MinecraftServerStatus $status
     * @return void
     */
    public function updateStatus(MinecraftServerStatus $status)
    {
        $this->status = $status;
        $this->save();

        MinecraftServerStatusChanged::dispatch($this);
    }

    public function scopeVisibleToUser(Builder $query, User $user): Builder
    {
        return $query
            ->where('owner_id', $user->id)
            ->orWhereHas('admins', function ($query) use ($user) {
                $query->where('users.id', $user->id);
            });
    }

    // used to determine the access level of the user to this server
    public function accessRoleFor(User $user): ?string
    {
        if ($this->owner_id === $user->id) {
            return 'owner';
        }

        if (
            $this->relationLoaded('admins')
            && $this->admins->contains('id', $user->id)
        ) {
            return 'admin';
        }

        return null;
    }

    public function getDeployName(): string
    {
        return "minecraft-{$this->id}";
    }

    public function getEnvName(): string
    {
        return "minecraft-env-{$this->id}";
    }
    
    public function getStorageName(): string
    {
        return "minecraft-{$this->id}-storage";
    }

    public function getServiceName(): string
    {
        return "minecraft-{$this->id}-console-service";
    }

    public function getHost(): string
    {
        return "{$this->getServiceName()}.games.svc.cluster.local";
    }

    public function getRconSecretName(): string
    {
        return "minecraft-{$this->id}-rcon";
    }
}
