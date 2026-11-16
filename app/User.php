<?php

namespace App;

use App\Notifications\ResetPassword;
use App\Notifications\VerifyEmail;
use Exception;
use Throwable;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject //, MustVerifyEmail
{
    use Notifiable;


    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'first_name', 'last_name', 'email', 'password', 'time_zone', 'role', 'student_id'
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password', 'remember_token',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];


    /**
     * Get the oauth providers.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function oauthProviders()
    {
        return $this->hasMany(OAuthProvider::class);
    }

    /**
     * Send the password reset notification.
     *
     * @param string $token
     * @return void
     */
    public function sendPasswordResetNotification($token)
    {
        $this->notify(new ResetPassword($token));
    }

    /**
     * Send the email verification notification.
     *
     * @return void
     */
    public function sendEmailVerificationNotification()
    {
        $this->notify(new VerifyEmail);
    }

    /**
     * @return int
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [];
    }

    public function enrollments()
    {
        return $this->belongsToMany('App\Course', 'enrollments')->withTimestamps();
    }

    public function extensions()
    {
        return $this->hasMany('App\Extension');
    }

    public function learningTrees()
    {
        return $this->hasMany('App\LearningTree');
    }

    public function getFullName(int $user_id)
    {
        return DB::table('users')
            ->select(DB::raw("CONCAT(`first_name`,' ',`last_name`) AS name"))
            ->where('id', $user_id)
            ->first()
            ->name;
    }

    public function assignmentsAndAssignToTimingsByCourse(int $course_id)
    {
        $assignments_info = DB::table('assign_to_timings')
            ->join('assignments', 'assign_to_timings.assignment_id', '=', 'assignments.id')
            ->where('assignments.course_id', $course_id)
            ->select('assignments.id AS assignment_id', 'assign_to_timings.id AS assign_to_timing_id')
            ->get();
        $assignments = [];
        if ($assignments_info->isNotEmpty()) {
            foreach ($assignments_info as $value) {
                $assignments[] = ['assignment_id' => $value->assignment_id,
                    'assign_to_timing_id' => $value->assign_to_timing_id];
            }
        }
        return $assignments;
    }


    public function isDeveloper(): bool
    {
        return in_array($this->id, [1, 5, 96, 1387]);
    }

    /**
     * @return array
     */
    public function updateCentralIdentityId(): array
    {
        $response['type'] = 'error';
        if ($this->fake_student || $this->formative_student) {
            $response['type'] = 'success';
            return $response;
        }
        try {
            //staging LibreOne on dev, as at launch (OIDC)
            $result = (new OIDC())->getPrincipalAttributes($this->email);
            $uuid = $result['type'] === 'success' ? ($result['principal_attributes']['uuid'] ?? null) : null;
            if ($uuid) {
                $this->central_identity_id = $uuid;
                $this->save();
                $response['type'] = 'success';
            } else {
                //e.g. an account added from the Canvas roster (CanvasPreregistration) for someone with no LibreOne account
                $response['message'] = "Unable to create central identity ID.";
            }
        } catch (Throwable $e) {
            (new \App\Exceptions\Handler(app()))->report($e);
            $response['message'] = "Unable to create central identity ID.";
        }
        return $response;
    }

}
