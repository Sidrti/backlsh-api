<?php

namespace App\Helpers;

use App\Models\AttendanceSchedule;
use App\Models\Process;
use App\Models\Recognition;
use App\Models\User;
use App\Models\UserActivity;
use App\Models\UserProcessRating;
use App\Models\UserProductivitySummary;
use App\Models\UserSubActivity;
use App\Services\PayPalSubscriptions;
use Carbon\Carbon;
use Exception;
use File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Jobs\SendNotificationEmailJob;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use Stripe\Price;
use Stripe\Stripe;
use Stripe\Subscription;
use Intervention\Image\Facades\Image;
use ImageKit\ImageKit;

class Helper
{
    public static function computeType($process)
    {

        if ($process == 'firefox' || $process == 'chrome' || $process == 'edge' || $process == 'msedge' || $process == 'safari') {
            return 'BROWSER';
        } else {
            return 'APPLICATION';
        }
    }
    public static function computeActivityProductivityStatus($process, $userId)
    {
        $adminId = User::where('id', $userId)->value('parent_user_id');
        if ($adminId == 0) {
            $adminId = $userId;
        }

        $userProcessRatings = UserProcessRating::join('processes', 'processes.id', 'user_process_ratings.process_id')
            ->where('user_process_ratings.user_id', $adminId)
            ->where('processes.process_name', $process)
            ->first();

        return isset($userProcessRatings->rating) ? $userProcessRatings->rating : 'NEUTRAL';
    }
    public static function computeSubActivityProductivityStatus($url)
    {
        return 'NONPRODUCTIVE';
    }
    public static function saveImageToServer($file, $dir, $saveLocal = false)
    {
        $filename = rand(10000, 100000) . '_' . time() . '_' . $file->getClientOriginalName();
        if ($saveLocal) {
            $filePath = $file->storeAs($dir, $filename, 'public'); // 'public' disk to store in 'storage/app/public'
            return $filePath; // Return relative path, let the model accessor handle URL construction
        } else {
            // Generate a new filename with .webp extension
            $filename = rand(10000, 100000) . '_' . time() . '.webp';

            // Convert image to WebP format
            $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver());
            $image = $manager->read($file);

            $encodedImage = $image->toWebp(40);

            // Get the actual binary data - THIS IS THE FIX
            $webpImageData = (string) $encodedImage;

            // Convert to base64 for ImageKit upload
            $base64Image = base64_encode($webpImageData);

            $imageKit = new ImageKit(
                config('app.image_kit_public_key'),
                config('app.image_kit_private_key'),
                config('app.image_kit_url')
            );

            // Upload the converted image
            $response = $imageKit->uploadFile([
                 'file' => 'data:image/webp;base64,' . $base64Image,
                'fileName' => $filename,
                'folder' => '/screenshots/',
                'useUniqueFileName' => true,
            ]);

            // Check if the upload was successful
            if ($response->error === null) {
                // Get the URL of the uploaded image
                $fileUrl = $response->result->url;
                return $fileUrl;
            } else {
                // Log the error for debugging
                Log::error('ImageKit upload failed: ' . json_encode($response->error));
                return -1;
            }
        }
    }
    public static function sendEmail($to, $subject, $body, $name = "Max", $fromEmail = "hi@backlsh.in")
    {
        $headers = "MIME-Version: 1.0" . "\r\n";
        $headers .= "Content-type:text/html;charset=UTF-8" . "\r\n";
        // mail($to, $subject, $body,$headers);

        $credentials = \SendinBlue\Client\Configuration::getDefaultConfiguration()->setApiKey('api-key', config('app.sendinblue_key'));
        $apiInstance = new \SendinBlue\Client\Api\TransactionalEmailsApi(new \GuzzleHttp\Client(), $credentials);

        $sendSmtpEmail = new \SendinBlue\Client\Model\SendSmtpEmail([
            'subject' => $subject,
            'sender' => ['name' => 'Jamison', 'email' => $fromEmail],
            'replyTo' => ['name' => 'Support', 'email' => 'support@backlsh.com'],
            'to' => [['name' => $name, 'email' => $to]],
            'htmlContent' => $body,
        ]);

        try {
            $result = $apiInstance->sendTransacEmail($sendSmtpEmail);
            Log::info("Email Sent Successful to: ".$to);
            return true;
        } catch (Exception $e) {
            Log::info("Email Sent Failed to: ".$e->getMessage());
            return $e->getMessage();
        }
    }

    public static function sendMicrosoftTeamsNotificationToUser(string $teamsUserId, string $message): bool
    {
        try {
            $accessToken = self::getMicrosoftGraphAccessToken();
            if (!$accessToken) {
                return false;
            }

            $chatId = self::ensureMicrosoftTeamsOneToOneChat($accessToken, $teamsUserId);
            if (!$chatId) {
                return false;
            }

            return self::sendMicrosoftTeamsChatMessage($accessToken, $chatId, $message);
        } catch (Exception $e) {
            Log::error('Microsoft Teams notification failed', ['error' => $e->getMessage()]);
            return false;
        }
    }

    public static function sendMicrosoftTeamsWebhookNotification(string $message, ?string $webhookUrl = null): bool
    {
        $webhookUrl = $webhookUrl ?: config('services.microsoft_teams.webhook_url');

        if (!$webhookUrl) {
            Log::error('Microsoft Teams webhook URL is missing');
            return false;
        }

        $response = Http::post($webhookUrl, [
            'text' => $message,
        ]);

        if (!$response->successful()) {
            Log::error('Microsoft Teams webhook notification failed', ['status' => $response->status(), 'body' => $response->body()]);
            return false;
        }

        return true;
    }

    public static function sendMicrosoftTeamsWebhookNotificationToUser(int $userId, string $message): bool
    {
        $webhookUrl = User::where('id', $userId)->value('teams_webhook_url');

        if (!$webhookUrl) {
            Log::error('Microsoft Teams webhook URL missing for user', ['user_id' => $userId]);
            return false;
        }

        return self::sendMicrosoftTeamsWebhookNotification($message, $webhookUrl);
    }

    private static function getMicrosoftGraphAccessToken(): ?string
    {
        $tenantId = config('services.microsoft_graph.tenant_id');
        $clientId = config('services.microsoft_graph.client_id');
        $clientSecret = config('services.microsoft_graph.client_secret');

        if (!$tenantId || !$clientId || !$clientSecret) {
            Log::error('Microsoft Graph credentials missing in services config');
            return null;
        }

        $tokenUrl = "https://login.microsoftonline.com/{$tenantId}/oauth2/v2.0/token";

        $response = Http::asForm()->post($tokenUrl, [
            'client_id' => $clientId,
            'client_secret' => $clientSecret,
            'grant_type' => 'client_credentials',
            'scope' => 'https://graph.microsoft.com/.default',
        ]);

        if (!$response->successful()) {
            Log::error('Microsoft Graph token request failed', ['status' => $response->status(), 'body' => $response->body()]);
            return null;
        }

        return $response->json('access_token');
    }

    private static function ensureMicrosoftTeamsOneToOneChat(string $accessToken, string $teamsUserId): ?string
    {
        $response = Http::withToken($accessToken)
            ->post('https://graph.microsoft.com/v1.0/chats', [
                'chatType' => 'oneOnOne',
                'members' => [
                    [
                        '@odata.type' => '#microsoft.graph.aadUserConversationMember',
                        'roles' => ['owner'],
                        'user@odata.bind' => "https://graph.microsoft.com/v1.0/users('{$teamsUserId}')",
                    ],
                ],
            ]);

        if ($response->successful()) {
            return $response->json('id');
        }

        $body = $response->json();
        $errorCode = data_get($body, 'error.code');
        if ($response->status() === 409 || $errorCode === 'Conflict') {
            $existingChatId = data_get($body, 'error.details.0.target');
            if ($existingChatId) {
                return $existingChatId;
            }
        }

        Log::error('Microsoft Graph create chat failed', ['status' => $response->status(), 'body' => $response->body()]);
        return null;
    }

    private static function sendMicrosoftTeamsChatMessage(string $accessToken, string $chatId, string $message): bool
    {
        $response = Http::withToken($accessToken)
            ->post("https://graph.microsoft.com/v1.0/chats/{$chatId}/messages", [
                'body' => [
                    'contentType' => 'text',
                    'content' => $message,
                ],
            ]);

        if (!$response->successful()) {
            Log::error('Microsoft Graph send chat message failed', ['status' => $response->status(), 'body' => $response->body()]);
            return false;
        }

        return true;
    }
    public static function calculateTotalHoursByUserId($userId, $startDate, $endDate, $status = null, $convertFormatToReadableFormat = true)
    {
        $startDate = Carbon::parse($startDate)->toDateString();
        $endDate = Carbon::parse($endDate)->toDateString();

        $status = strtoupper((string) $status);

        if ($status === 'PRODUCTIVE') {
            $column = 'productive_seconds';
        } elseif ($status === 'NONPRODUCTIVE') {
            $column = 'nonproductive_seconds';
        } elseif ($status === 'NEUTRAL') {
            $column = 'neutral_seconds';
        } else {
            $column = 'total_seconds';
        }

        $totalSeconds = UserProductivitySummary::where('user_id', $userId)
            ->whereBetween('date', [$startDate, $endDate])
            ->sum($column);

        return $convertFormatToReadableFormat ? Helper::convertSecondsInReadableFormat($totalSeconds) : $totalSeconds;
    }
    public static function calculateTotalHoursByParentId($teamUserIds=[], $startDate, $endDate, $status = null, $convertFormatToReadableFormat = true)
    {
        $status = strtoupper((string) $status);

        if ($status === 'PRODUCTIVE') {
            $column = 'productive_seconds';
        } elseif ($status === 'NONPRODUCTIVE') {
            $column = 'nonproductive_seconds';
        } elseif ($status === 'NEUTRAL') {
            $column = 'neutral_seconds';
        } else {
            $column = 'total_seconds';
        }
        $totalSeconds = UserProductivitySummary::whereBetween('date', [$startDate, $endDate])
            ->wherein('user_id',$teamUserIds)
            ->sum($column);

        return $convertFormatToReadableFormat ? Helper::convertSecondsInReadableFormat($totalSeconds) : $totalSeconds;
    }
    // public static function calculateTotalHoursByParentId($userId, $startDate, $endDate, $status = null, $convertFormatToReadableFormat = true)
    // {
    //     $userActivities = UserActivity::join('users', 'users.id', '=', 'user_activities.user_id')
    //         ->where(function ($query) use ($userId) {
    //             $query->where('users.parent_user_id', $userId)
    //                 ->orWhere('users.id', $userId);
    //         })
    //         ->join('processes', 'processes.id', 'user_activities.process_id')
    //         ->whereRaw("DATE(user_activities.start_datetime) BETWEEN ? AND ?", [$startDate, $endDate])
    //         ->where('processes.process_name', '!=', '-1')
    //         ->where('processes.process_name', '!=', 'LockApp')
    //         ->where('processes.process_name', '!=', 'Idle')
    //         ->whereRaw("DATE(user_activities.end_datetime) BETWEEN ? AND ?", [$startDate, $endDate])
    //         ->whereRaw("DATE(user_activities.start_datetime) = DATE(user_activities.end_datetime)")
    //         ->get();

    //     $filteredActivities = $status ? $userActivities->where('productivity_status', $status) : $userActivities;

    //     // return round($filteredActivities->sum(function ($activity) {
    //     //     return Carbon::parse($activity->end_datetime)->diffInSeconds(Carbon::parse($activity->start_datetime)) / 3600;
    //     // }), 1);

    //     $totalSeconds = $filteredActivities->sum(function ($activity) {
    //         return Carbon::parse($activity->end_datetime)->diffInSeconds(Carbon::parse($activity->start_datetime));
    //     });

    //     return $convertFormatToReadableFormat ? Helper::convertSecondsInReadableFormat($totalSeconds) : $totalSeconds;
    // }
    public static function getUserAttendance($userId, $startDate, $endDate)
    {
        $daysPresent = 0;
        $totalDays = 0;
        // Iterate over each day of the month
        for ($date = $startDate; $date->lte($endDate); $date->addDay()) {
            // Get the user activities for the current day
            $userActivities = UserActivity::where('user_id', $userId)
                ->whereDate('start_datetime', $date->toDateString())
                ->get();

            $schedule = AttendanceSchedule::where('start_date', '<=', $date)
                ->where('end_date', '>=', $date)
                ->whereHas('users', function ($query) use ($userId) {
                    $query->where('user_id', $userId);
                })
                ->first();

            // Calculate the total working hours for the day
            $totalHours = 0;
            foreach ($userActivities as $activity) {
                $hours = (int) Carbon::parse($activity->end_datetime)->diffInSeconds(Carbon::parse($activity->start_datetime), true) / 3600;
                $totalHours += $hours;
            }

            // If the total working hours for the day exceed 4, increment the days present counter
            if ($schedule) {
                ($totalHours >= $schedule->min_hours) ? $daysPresent++ : (($totalHours > 0) ? $daysPresent = $daysPresent + 0.5 : $daysPresent);
            } else {
                if ($totalHours > 1) {
                    $daysPresent++;
                }
            }


            $totalDays++;
        }

        return ['days_present' => $daysPresent, 'total_days' => $totalDays];
    }
    public static function getTopProcesses($days=7,$teamUserIds)
    {
      $today = Carbon::today();
      $startDate = $today->copy()->subDays($days - 1)->startOfDay()->format('Y-m-d H:i:s');
      $endDate   = $today->endOfDay()->format('Y-m-d H:i:s');



        $totalTime = Helper::calculateTotalHoursByParentId($teamUserIds, $startDate, $endDate, null, false,false);
        // Main query
        $query = UserActivity::selectRaw(
            'processes.id,
             processes.process_name,
             processes.type,
              processes.icon as icon_url,
             SUM(TIMESTAMPDIFF(SECOND, user_activities.start_datetime, user_activities.end_datetime)) as total_seconds,
             user_activities.productivity_status'
        )
            ->join('processes', 'user_activities.process_id', '=', 'processes.id')
            ->whereBetween('start_datetime', [$startDate, $endDate])
            ->whereIn('user_activities.user_id', $teamUserIds)
            ->where('processes.process_name', '!=', '-1')
            ->where('processes.process_name', '!=', 'LockApp')
            ->where('processes.process_name', '!=', 'Idle')
            ->groupBy('processes.id', 'processes.process_name', 'processes.type', 'processes.icon', 'productivity_status')
            ->orderByDesc('total_seconds')
            ->limit(5)
            ->get()
            ->map(function ($process) use ($totalTime) {
                $process->icon_url = asset('storage/' . ($process->icon_url ??config(('app.process_default_image'))));
                $process->time_used_human = Helper::convertSecondsInReadableFormat($process->total_seconds);
                $process->percentage_time = $totalTime > 0 ? round(($process->total_seconds / $totalTime) * 100, 2) : 0;
                return $process;
            });

        return $query;
    }
    public static function getTopWebsites($days = 7,$teamUserIds)
    {
    $today = Carbon::today();
    $startDate = $today->copy()->subDays($days - 1)->startOfDay()->format('Y-m-d H:i:s');
    $endDate   = $today->endOfDay()->format('Y-m-d H:i:s');


        // Calculate total time for percentage calculation
        $totalTime = Helper::calculateTotalHoursByParentId($teamUserIds, $startDate, $endDate, null, false,false);

        // Main query
        $query = UserSubactivity::selectRaw(
                'SUM(TIMESTAMPDIFF(SECOND, user_sub_activities.start_datetime, user_sub_activities.end_datetime)) as total_seconds,
                user_sub_activities.productivity_status,
                processes.process_name,
                processes.icon,
                processes.type as process_type'
            )
            ->join('user_activities', 'user_sub_activities.user_activity_id', '=', 'user_activities.id')
            ->join('processes', 'user_sub_activities.process_id', '=', 'processes.id')
            ->whereIn('user_activities.user_id', $teamUserIds)
            ->whereBetween('user_sub_activities.start_datetime', [$startDate, $endDate])
            ->whereNotIn('processes.process_name', ['-1', 'LockApp', 'Idle'])
            ->groupBy('user_sub_activities.productivity_status', 'processes.process_name', 'processes.icon', 'processes.type')
            ->orderByDesc('total_seconds')
            ->limit(5)
            ->get()
            ->map(function ($website) use ($totalTime) {
                $website->icon_url = asset('storage/' . ($website->icon ?? config('app.process_default_image')));
                $website->time_used_human = Helper::convertSecondsInReadableFormat($website->total_seconds);
                $website->percentage_time = $totalTime > 0 ? round(($website->total_seconds / $totalTime) * 100, 2) : 0;
                return $website;
            });

        return $query;
    }

    public static function getDomainFromUrl($url)
    {
        if (!preg_match('/^https?:\/\//', $url)) {
            $url = 'http://' . $url;
        }
        $parsedUrl = parse_url($url);
        $domain = isset($parsedUrl['host']) ? $parsedUrl['host'] : '';
        if (substr($domain, 0, 4) == 'www.') {
            $domain = substr($domain, 4);
        }

        return $domain;
    }
    public static function getMembersOnlineCount($userId)
    {
        $thresholdTime = Carbon::now()->subMinutes(10);
        $today = Carbon::today();

        // $onlineMembersCount = UserProductivitySummary::where('date', $today->format('Y-m-d'))
        //     ->where('user_productivity_summaries.updated_at', '>=', $thresholdTime)
        //     ->join('users', 'users.id', 'user_productivity_summaries.user_id')
        //     ->where('user_productivity_summaries.total_seconds', '>', 0)
        //     ->where(function ($query) use ($userId) {
        //         $query->where('users.parent_user_id', $userId)
        //             ->orWhere('users.id', $userId);
        //     })
        //     ->distinct('user_productivity_summaries.user_id')
        //     ->count();

        $onlineMembersCount = UserActivity::whereDate('user_activities.start_datetime', $today)
            ->join('users', 'users.id', 'user_activities.user_id')
            ->where('start_datetime', '>=', $thresholdTime)
            ->where(function ($query) use ($userId) {
                $query->where('users.parent_user_id', $userId)
                    ->orWhere('users.id', $userId);
            })
            ->distinct('user_activities.user_id')
            ->count();

        return $onlineMembersCount;
    }
    public static function createNewUser($name, $email, $password, $loginType, $role, $parentId = 0, $mobile = null, $countryCode = null)  //loginType - 1 (Normal),  2 - Google,  3 - linkedin
    {
        $randomSeed = uniqid();
        $style = 'avataaars'; // You can change style

        $avatarUrl = "https://api.dicebear.com/7.x/$style/svg?seed=$randomSeed";

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt($password),
            'login_type' => $loginType,
            'role' => $role,
            'is_verified' => $parentId > 0 || $loginType == 2 || $loginType == 3 ? 1 : 0,
            'parent_user_id' => $parentId,
            'trial_ends_at' => now()->addDays(14),
            'profile_picture' => $avatarUrl,
            'mobile' => $mobile,
            'country_code' => $countryCode,
        ]);

        return $user;
    }
    public static function getUserSubscription($userId)
    {
        $user = User::find($userId);
        $teamMemberCount = User::where('parent_user_id', $user->id)->count() + 1;
        if ($user->isPayPalSubscribed()) {
            $subscription = $user->subscriptions()->first();
            $paypalSubscriptionId = $subscription->stripe_id;

            if ($subscription) {
                $priceAmount = (float) $subscription->stripe_price / (float) config('app.unit_price');
                $currency = '$';
                if ($subscription->name == 'LTD') {
                    $current_period_end = Carbon::now()->addYears(10)->format('Y-m-d');
                } else {
                    $current_period_end = Carbon::parse($subscription->ends_at)->format('Y-m-d');
                }
                $current_period_start = Carbon::parse($subscription->created_at)->format('Y-m-d');
                $totalAmount = $subscription->stripe_price;
            }
        } else {
            $priceAmount = config('app.unit_price');
            $totalAmount = (float) config('app.unit_price') * $teamMemberCount;
            $currency = '$';
            $current_period_end = $user->created_at;
            $current_period_start = $user->trial_ends_at;
        }



        $remainingTrialDays = 0;
        if ($user->onTrial()) {
            $currentDate = Carbon::now();

            $remainingTrialDays = (int) $currentDate->diffInDays($user->trial_ends_at, true);
        }
        return [
            'trial' => $user->onTrial(),
            'subscribed' => $user->isPayPalSubscribed(),
            'price' => $priceAmount,
            'total_price' => $totalAmount,
            'currency' => $currency,
            'current_period_end' => $current_period_end,
            'current_period_start' => $current_period_start,
            'member_count' => $teamMemberCount,
            'remaining_trial_days' => $remainingTrialDays
        ];
    }
    protected static function getPayPalSubscription($subscriptionId)
    {
        try {
            $paypal = new PayPalClient;
            $paypal->setApiCredentials(config('paypal'));
            $paypal->getAccessToken();
            $response = $paypal->showSubscriptionDetails($subscriptionId);

            if (isset($response['id']) && $response['id'] == $subscriptionId) {
                return $response;
            } else {
                return null;
            }
        } catch (Exception $e) {
            Log::error('Error fetching PayPal subscription: ' . $e->getMessage());
            return null;
        }
    }
    public static function convertSecondsInReadableFormat($totalSeconds)
    {
        $hours = floor($totalSeconds / 3600);
        $minutes = floor(($totalSeconds % 3600) / 60);

        $formattedTime = '';
        if ($totalSeconds <= 0) {
            return "0m";
        }
        if($totalSeconds < 60){
            return "{$totalSeconds}s";
        }
        if ($hours > 0) {
            $formattedTime .= "{$hours}h ";
        }
        if ($minutes > 0) {
            $formattedTime .= "{$minutes}m";
        }

        // If there are no hours or minutes, display "0m"
        if (empty($formattedTime)) {
            $formattedTime = '0m';
        }

        return $formattedTime;
    }
    public static function getWeeklyProductivityReport($teamUserIds)
    {
        // Get the start and end of the current week (Monday to Sunday)
        $startOfWeek = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $endOfWeek = Carbon::now()->endOfWeek(Carbon::SUNDAY);
        // Get productivity summaries for the week
        $summaries = DB::table('user_productivity_summaries')
            ->whereIn('user_id', $teamUserIds)
            ->whereBetween('date', [$startOfWeek->format('Y-m-d'), $endOfWeek->format('Y-m-d')])
            ->select(
                'date',
                DB::raw('SUM(productive_seconds) as productive_seconds'),
                DB::raw('SUM(nonproductive_seconds) as nonproductive_seconds'),
                DB::raw('SUM(neutral_seconds) as neutral_seconds'),
                DB::raw('SUM(total_seconds) as total_seconds')
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $weeklyReport = [];

        foreach ($summaries as $summary) {
            $date = Carbon::parse($summary->date);
            $productivePercent = 0;

            // Calculate productivity percentage (only if there's actual tracked time)
            if ($summary->total_seconds > 0) {
                $productivePercent = round(($summary->productive_seconds / $summary->total_seconds) * 100);
            }

            $weeklyReport[] = [
                'day' => $date->format('D'), // Mon, Tue, etc.
                'date' => $date->format('d-m-Y'),
                'productivity_percent' => $productivePercent,
                'productive_time' => Helper::convertSecondsInReadableFormat($summary->productive_seconds),
                'nonproductive_time' => Helper::convertSecondsInReadableFormat($summary->nonproductive_seconds),
                'neutral_time' => Helper::convertSecondsInReadableFormat($summary->neutral_seconds),
                'total_time' => Helper::convertSecondsInReadableFormat($summary->total_seconds),
                'productive_hours' => round($summary->productive_seconds / 3600, 2),
                'nonproductive_hours' => round($summary->nonproductive_seconds / 3600, 2),
                'neutral_hours' => round($summary->neutral_seconds / 3600, 2)
            ];
        }

        // Fill in missing days with zero values
        $completeReport = [];
        $currentDate = $startOfWeek->copy();

        while ($currentDate <= $endOfWeek) {
            $dateStr = $currentDate->format('Y-m-d');
            $found = false;

            foreach ($weeklyReport as $dayReport) {
                if (Carbon::parse($dayReport['date'])->format('Y-m-d') === $dateStr) {
                    $completeReport[] = $dayReport;
                    $found = true;
                    break;
                }
            }

            if (!$found) {
                $completeReport[] = [
                    'day' => $currentDate->format('D'),
                    'date' => $currentDate->format('d-m-Y'),
                    'productivity_percent' => 0,
                    'productive_time' => '0m',
                    'nonproductive_time' => '0m',
                    'neutral_time' => '0m',
                    'total_time' => '0m',
                    'productive_hours' => 0,
                    'nonproductive_hours' => 0,
                    'neutral_hours' => 0
                ];
            }

            $currentDate->addDay();
        }

        // Calculate totals for the week to determine UI action
        $totalProductiveSeconds = $summaries->sum('productive_seconds');
        $totalNonproductiveSeconds = $summaries->sum('nonproductive_seconds');
        $totalNeutralSeconds = $summaries->sum('neutral_seconds');
        $totalSeconds = $summaries->sum('total_seconds');

        // Determine UI action based on work type
        $uiAction = "NO_BUTTON";

        if ($totalSeconds == 0) {
            // No work at all - show download button
            //$uiAction = 'SHOW_DOWNLOAD_BUTTON';
            $uiAction = 'SHOW_PRODUCTIVITY_RATINGS_BUTTON';
        } elseif ($totalProductiveSeconds == 0 && $totalNonproductiveSeconds == 0 && $totalNeutralSeconds > 0) {
            // Only neutral work - show productivity ratings button
            $uiAction = 'SHOW_PRODUCTIVITY_RATINGS_BUTTON';
        }

        return [
            'days' => $completeReport,
            'ui_action' => $uiAction
        ];
    }
    public static function getTodaysAttendanceCount($teamUserIds)
    {
        $today = Carbon::today()->format('Y-m-d');
        $attendanceCount = UserProductivitySummary::where('date', $today)
            ->whereIn('user_id', $teamUserIds)
            ->count();
            return $attendanceCount;
    }
    public static function hasUsedBacklsh($teamUserIds)
    {
        $usedCount = UserProductivitySummary::whereIn('user_id', $teamUserIds)
            ->where('total_seconds', '>', 0)
            ->count();
            return $usedCount > 0;
    }
    // Add these methods to your existing Helper.php class (app/Helpers/Helper.php)

/**
 * Get projects list for specific user
 *
 * @param int $userId User ID
 * @param string $startDate Start date
 * @param string $endDate End date
 * @return array Projects assigned to user with details
 */
public static function getProjectsForUser($userId, $status = 'all')
{
    $query = DB::table('projects')
        ->join('project_members', 'projects.id', '=', 'project_members.project_id')
        ->where('project_members.user_id', $userId);

    // Add status filter
    if ($status !== 'all') {
        if ($status === 'overdue') {
            $query->where('projects.end_date', '<', Carbon::now())
                  ->where('projects.status', '!=', 'COMPLETED');
        } else {
            $query->where('projects.status', strtoupper($status));
        }
    }

    $projects = $query->select(
        'projects.id',
        'projects.name as project_name',
        'projects.status',
        'projects.start_date',
        'projects.end_date'
    )->get();

    $projectsList = [];

    foreach ($projects as $project) {
        $timeSpentByUser = self::calculateProjectTimeByUser($project->id,$userId);
        $totalTimeTracked = self::calculateTotalProjectTime($project->id);
        $timeProgressPercentage = $totalTimeTracked > 0 ? (($timeSpentByUser/$totalTimeTracked) * 100) : 0;

        $tasks = self::calculateProjectProgress($project->id);

        $projectsList[] = [
            'project_id' => $project->id,
            'project_name' => $project->project_name,
            'status' => $project->status,
            'time_spent' => self::convertSecondsInReadableFormat($timeSpentByUser),
            'time_spent_seconds' => $timeSpentByUser,
            'total_time_tracked' => self::convertSecondsInReadableFormat($totalTimeTracked),
            'total_time_tracked_seconds' => $totalTimeTracked,
            'task_done' => $tasks['completedTasks'],
            'task_assigned' => $tasks['totalTasksAssigned'],
            'time_progress_percentage' => round($timeProgressPercentage,1),
            'start_date' => $project->start_date ? Carbon::parse($project->start_date)->format('d-m-Y') : null,
            'end_date' => $project->end_date ? Carbon::parse($project->end_date)->format('d-m-Y') : null,
        ];
    }

    return $projectsList;
}

/**
 * Get active projects list for entire team
 *
 * @param array $teamUserIds Array of team user IDs
 * @param string $startDate Start date
 * @param string $endDate End date
 * @return array Active projects with team statistics
 */
public static function getActiveProjectsForTeam($teamUserIds, $startDate, $endDate)
{
    // Get all active projects that have team members
    $projects = DB::table('projects')
        ->join('project_members', 'projects.id', '=', 'project_members.project_id')
        ->whereIn('project_members.user_id', $teamUserIds)
        ->where('projects.status', 'ACTIVE')
        ->select(
            'projects.id',
            'projects.name as project_name',
            'projects.status',
            'projects.start_date',
            'projects.end_date'
        )
        ->distinct()
        ->get();

    // Calculate total time tracked by entire team (not just on projects)
    // $totalTeamTimeTracked = DB::table('user_activities')
    //     ->whereIn('user_id', $teamUserIds)
    //     ->sum(DB::raw('TIMESTAMPDIFF(SECOND, start_datetime, end_datetime)')) ?? 0;

    $totalTeamTimeTracked = Helper::calculateTotalHoursByParentId($teamUserIds, $startDate, $endDate, null, false,false);

    $projectsList = [];

    foreach ($projects as $project) {
        // Time spent by entire team on this project
        $timeSpentByTeam = self::calculateTotalProjectTime($project->id);

        // Calculate percentage of total team time spent on this project
        $percentageOfTotalTime = $totalTeamTimeTracked > 0
            ? round(($timeSpentByTeam / $totalTeamTimeTracked) * 100, 2)
            : 0;

        // Calculate progress percentage based on completed vs total tasks
        $taskProgress = self::calculateProjectProgress($project->id);
        $progressPercentage = 0;
        if (!empty($taskProgress['totalTasksAssigned']) && $taskProgress['totalTasksAssigned'] > 0) {
            $progressPercentage = ($taskProgress['completedTasks'] / $taskProgress['totalTasksAssigned']) * 100;
        }

        $projectsList[] = [
            'project_id' => $project->id,
            'project_name' => $project->project_name,
            'status' => $project->status,
            'time_spent' => self::convertSecondsInReadableFormat($timeSpentByTeam),
            'time_spent_seconds' => $timeSpentByTeam,
            'total_time_tracked' => self::convertSecondsInReadableFormat($timeSpentByTeam),
            'total_time_tracked_seconds' => $timeSpentByTeam,
            'task_done' => $taskProgress['completedTasks'],
            'task_assigned' => $taskProgress['totalTasksAssigned'],
            'time_progress_percentage' => $percentageOfTotalTime,
            'percentage_of_total_time' => $percentageOfTotalTime,
            'progress_percentage' => round($progressPercentage, 2),
            'start_date' => $project->start_date ? Carbon::parse($project->start_date)->format('d-m-Y') : null,
            'end_date' => $project->end_date ? Carbon::parse($project->end_date)->format('d-m-Y') : null,
        ];
    }

    // Sort by time spent descending
    usort($projectsList, function($a, $b) {
        return $b['time_spent_seconds'] - $a['time_spent_seconds'];
    });

    return $projectsList;
}

    /**
     * Calculate time spent by specific user on a project
     *
     * @param int $projectId Project ID
     * @param int $userId User ID
     * @param string $startDate Start date
     * @param string $endDate End date
     * @return int Total seconds
     */
    public static function calculateProjectTimeByUser($projectId, $userId)
    {
        $totalSeconds = DB::table('user_activities')
            ->where('user_id', $userId)
            ->where('project_id', $projectId)
            ->sum(DB::raw('TIMESTAMPDIFF(SECOND, start_datetime, end_datetime)'));

        return $totalSeconds ?? 0;
    }

    /**
     * Calculate total time tracked on a project by all users
     *
     * @param int $projectId Project ID
     * @param string $startDate Start date
     * @param string $endDate End date
     * @return int Total seconds
     */
    public static function calculateTotalProjectTime($projectId)
    {
        $totalSeconds = DB::table('user_activities')
            ->where('project_id', $projectId)
            ->sum(DB::raw('TIMESTAMPDIFF(SECOND, start_datetime, end_datetime)'));

        return $totalSeconds ?? 0;
    }

    /**
     * Calculate project progress based on completed tasks
     *
     * @param int $projectId Project ID
     * @return float Progress percentage
     */
    public static function calculateProjectProgress($projectId)
    {
        $totalTasks = DB::table('tasks')
            ->where('project_id', $projectId)
            ->count();

        if ($totalTasks === 0) {
            return [
                'totalTasksAssigned' => 0,
                'completedTasks' => 0
            ];
        }

        $completedTasks = DB::table('tasks')
            ->where('project_id', $projectId)
            ->where('status', 'DONE')
            ->count();

        return [
            'totalTasksAssigned' => $totalTasks,
            'completedTasks' => $completedTasks
        ];
    }

    /**
     * Get total projects assigned count
     *
     * @param int $userId User ID
     * @return int Count
     */
    public static function getTotalProjectsAssigned($userId)
    {
        return DB::table('project_members')
            ->where('user_id', $userId)
            ->count();
    }

    /**
     * Get total tasks assigned count
     *
     * @param int $userId User ID
     * @return int Count
     */
    public static function getTotalTasksAssigned($userId)
    {
        return DB::table('tasks')
            ->where('assignee_id', $userId)
            ->count();
    }

    /**
     * Get count of overdue tasks for user
     *
     * @param int $userId User ID
     * @return int Count
     */
    public static function getTasksOverdue($userId, $team = true)
    {
        return DB::table('tasks')
            ->when($team, function ($query) use ($userId) {
                // If $team is true, use whereIn
                $query->whereIn('assignee_id', $userId);
            }, function ($query) use ($userId) {
                // If $team is false, use where
                $query->where('assignee_id', $userId);
            })
            ->where('status', '!=', 'DONE')
            ->where('due_date', '<', Carbon::now())
            ->count();
    }
  public static function getProjectCountByStatus($userId,$status="OVERDUE",$teamUserIds=[])
  {
        $status = strtoupper((string) $status);
        $today = Carbon::now()->toDateString();

        $query = DB::table('projects')
            ->where(function ($query) use ($userId,$teamUserIds) {
                // Projects created by the user
                $query->where('created_by',$userId )
                      // OR Projects where the user is a member (using a correlated subquery on the project_members table)
                      ->orWhereExists(function ($subquery) use ($userId,$teamUserIds) {
                          $subquery->select(DB::raw(1))
                                   ->from('project_members')
                                   // FIX: Use whereColumn for correlated query to ensure proper binding
                                   ->whereColumn('project_members.project_id', 'projects.id')
                                   ->whereIn('project_members.user_id', $teamUserIds);
                      });
            });

        if ($status === 'OVERDUE') {
            // An overdue project is an ACTIVE project that is past its end date.
            $query->where('status', 'ACTIVE')
                  ->whereNotNull('end_date')
                  ->where('end_date', '<', $today);
        } else {
            // Filter by one of the standard ENUM statuses (ACTIVE, ON_HOLD, COMPLETED, CANCELLED)
            $validStatuses = ['ACTIVE', 'ON_HOLD', 'COMPLETED', 'CANCELLED'];

            if (in_array($status, $validStatuses)) {
                $query->where('status', $status);
            } else {
                // If an invalid status is passed, return 0
                return 0;
            }
        }
        return $query->count();
    }

    /**
     * Send a notification to a user (saves to DB + sends email).
     *
     * @param int $userId          The user to notify
     * @param string $type         Notification type (e.g. TASK_ASSIGNED, TASK_STATUS_CHANGED, PROJECT_ASSIGNED, PROJECT_MEMBER_ADDED)
     * @param string $title        Short notification title
     * @param string $message      Notification message body
     * @param int|null $triggeredBy  User ID who triggered the notification
     * @param string|null $relatedType  Related model type (e.g. 'task', 'project')
     * @param int|null $relatedId     Related model ID
     * @param array $emailDetails   Key-value pairs to show in the email details table
     * @param string|null $actionUrl   Optional CTA button URL
     * @param string|null $actionText  Optional CTA button text
     * @param bool $sendEmail       Whether to send an email notification
     * @return \App\Models\Notification|null
     */
    public static function sendNotification(
        int $userId,
        string $type,
        string $title,
        string $message,
        ?int $triggeredBy = null,
        ?string $relatedType = null,
        ?int $relatedId = null,
        array $emailDetails = [],
        ?string $actionUrl = null,
        ?string $actionText = null,
        bool $sendEmail = true
    ) {
        try {
            $notification = \App\Models\Notification::create([
                'user_id' => $userId,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'triggered_by' => $triggeredBy,
                'related_type' => $relatedType,
                'related_id' => $relatedId,
            ]);

            if ($sendEmail) {
                SendNotificationEmailJob::dispatch($userId, $title, $message, $emailDetails, $actionUrl, $actionText);
            }

            return $notification;
        } catch (Exception $e) {
            Log::error('Failed to send notification', [
                'user_id' => $userId,
                'type' => $type,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public static function syncUsersToBrevo()
    {
        set_time_limit(0);
        $apiKey = config('app.sendinblue_key_contact');
        if (!$apiKey) {
            return "Brevo API key not found in config.";
        }
        Log::info('Brevo API key: ' . $apiKey);

        $credentials = \SendinBlue\Client\Configuration::getDefaultConfiguration()->setApiKey('api-key', $apiKey);
        $contactsApi = new \SendinBlue\Client\Api\ContactsApi(new \GuzzleHttp\Client(), $credentials);

        // 1. Get List IDs
        $registeredListId =  5;
        $trialDownloadedListId = 10;

        // 2. Get Users with parent_user_id = 0
        $users = User::where('parent_user_id', 0)->get();
        $syncedCount = 0;
        $skippedCount = 0;
        $failedCount = 0;

        // Optimize: Pre-fetch which users have used the tracker
        $userIdsWithTracker = UserProductivitySummary::whereIn('user_id', $users->pluck('id'))
            ->where('total_seconds', '>', 0)
            ->distinct()
            ->pluck('user_id')
            ->toArray();

        foreach ($users as $user) {
            try {
                // Determine list
                $hasUsedTracker = in_array($user->id, $userIdsWithTracker);
                $listId = $hasUsedTracker ? $trialDownloadedListId : $registeredListId;

                // Split name
                $parts = explode(' ', $user->name, 2);
                $firstname = $parts[0];
                $lastname = $parts[1] ?? '';

                // Create contact
                $createContact = new \SendinBlue\Client\Model\CreateContact([
                    'email' => $user->email,
                    'attributes' => [
                        'FIRSTNAME' => $firstname,
                        'LASTNAME' => $lastname
                    ],
                    'listIds' => [(int)$listId]
                ]);

                $contactsApi->createContact($createContact);
                $syncedCount++;
            } catch (\Exception $e) {
                // If contact already exists, createContact throws an exception
                // Check if it's a conflict/already exists error
                if (str_contains($e->getMessage(), 'Contact already exist')) {
                    $skippedCount++;
                } else {
                    Log::error("Failed to sync user {$user->id} to Brevo: " . $e->getMessage());
                    $failedCount++;
                }
            }
        }

        return "Successfully synced {$syncedCount} users. {$skippedCount} users already existed. {$failedCount} failed.";
    }

    private static function getBrevoListIdByName($contactsApi, $name)
    {
        try {
            $lists = $contactsApi->getLists(100, 0);
            foreach ($lists->getLists() as $list) {
                if ($list->getName() === $name) {
                    return $list->getId();
                }
            }
        } catch (\Exception $e) {
            Log::error("Brevo error fetching lists: " . $e->getMessage());
        }
        return null;
    }

    public static function getRecognitionLeaderboard($userId, $teamAdminId = null)
    {
        $user = User::find($userId);
        if (!$user) {
            return null;
        }

        $adminId = $teamAdminId ?: $user->getAdminId();
        $teamUsers = User::where('parent_user_id', $adminId)
            ->orWhere('id', $adminId)
            ->select('id', 'name', 'email', 'profile_picture', 'role')
            ->get();

        $teamUserIds = $teamUsers->pluck('id')->toArray();
        $teamSize = count($teamUserIds);
        $isSmallTeam = $teamSize < 5;

        // Current Month bounds
        $currentMonthStart = Carbon::now()->startOfMonth();
        $currentMonthEnd = Carbon::now()->endOfMonth();
        $currentMonthLabel = Carbon::now()->format('F Y');

        // Fetch recognitions with sender details in current month
        $monthRecognitions = Recognition::with(['sender:id,name,email,profile_picture'])
            ->whereIn('recipient_id', $teamUserIds)
            ->whereBetween('created_at', [$currentMonthStart, $currentMonthEnd])
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('recipient_id');

        // Build rankings
        $leaderboardMembers = $teamUsers->map(function ($u) use ($monthRecognitions, $userId) {
            $userRecs = $monthRecognitions->get($u->id, collect())->map(function ($rec) {
                $senderPic = $rec->sender ? (new User(['profile_picture' => $rec->sender->profile_picture]))->profile_picture : null;
                return [
                    'id' => $rec->id,
                    'sender_id' => $rec->sender_id,
                    'sender_name' => $rec->sender ? $rec->sender->name : 'Teammate',
                    'sender_profile_picture' => $senderPic,
                    'preset_type' => $rec->preset_type,
                    'message' => $rec->message,
                    'created_at' => $rec->created_at ? $rec->created_at->toISOString() : null,
                    'created_at_human' => $rec->created_at ? $rec->created_at->diffForHumans() : '',
                    'date_formatted' => $rec->created_at ? $rec->created_at->format('M d, Y') : '',
                ];
            })->values()->toArray();

            $count = count($userRecs);

            return [
                'user_id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'profile_picture' => (new User(['profile_picture' => $u->profile_picture]))->profile_picture,
                'count' => (int) $count,
                'received' => (int) $count,
                'recognitions' => $userRecs,
                'is_current_user' => (int) $u->id === (int) $userId,
            ];
        })->sortByDesc('count')->values();

        // Assign ranks (1-based)
        $rankedMembers = [];
        $currentUserRecs = $monthRecognitions->get($userId, collect())->map(function ($rec) {
            $senderPic = $rec->sender ? (new User(['profile_picture' => $rec->sender->profile_picture]))->profile_picture : null;
            return [
                'id' => $rec->id,
                'sender_id' => $rec->sender_id,
                'sender_name' => $rec->sender ? $rec->sender->name : 'Teammate',
                'sender_profile_picture' => $senderPic,
                'preset_type' => $rec->preset_type,
                'message' => $rec->message,
                'created_at' => $rec->created_at ? $rec->created_at->toISOString() : null,
                'created_at_human' => $rec->created_at ? $rec->created_at->diffForHumans() : '',
                'date_formatted' => $rec->created_at ? $rec->created_at->format('M d, Y') : '',
            ];
        })->values()->toArray();

        $currentUserStats = [
            'received' => count($currentUserRecs),
            'recognitions' => $currentUserRecs,
            'rank' => null,
            'rank_formatted' => null,
            'is_small_team' => $isSmallTeam,
            'team_size' => $teamSize,
        ];

        // Assign ranks with proper tie handling (only count > 0 gets ranked)
        $rankedMembers = [];
        $currentRank = 0;
        $itemsAtRank = 0;
        $prevCount = null;

        foreach ($leaderboardMembers as $m) {
            if ($m['count'] > 0) {
                if ($m['count'] !== $prevCount) {
                    $currentRank = $currentRank + $itemsAtRank + 1;
                    $itemsAtRank = 0;
                    $prevCount = $m['count'];
                }
                $itemsAtRank++;
                $m['rank'] = $currentRank;
            } else {
                $m['rank'] = null;
            }

            $rankedMembers[] = $m;

            if ($m['user_id'] === $userId) {
                $currentUserStats['rank'] = $m['rank'];
                if ($m['rank']) {
                    $currentUserStats['rank_formatted'] = $isSmallTeam ? null : "#{$m['rank']} of {$teamSize}";
                } else {
                    $currentUserStats['rank_formatted'] = 'Unranked';
                }
            }
        }

        // Top Receivers for the card (top 5 with count > 0)
        $topReceivers = collect($rankedMembers)->filter(function ($m) {
            return $m['count'] > 0;
        })->take(5)->values();

        // ==========================================
        // --- TOP GIVERS RANKINGS (Current Month) ---
        // ==========================================
        $monthGivenRecognitions = Recognition::with(['recipient:id,name,email,profile_picture'])
            ->whereIn('sender_id', $teamUserIds)
            ->whereBetween('created_at', [$currentMonthStart, $currentMonthEnd])
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('sender_id');

        $giverMembers = $teamUsers->map(function ($u) use ($monthGivenRecognitions, $userId) {
            $userGivenRecs = $monthGivenRecognitions->get($u->id, collect())->map(function ($rec) {
                $recipientPic = $rec->recipient ? (new User(['profile_picture' => $rec->recipient->profile_picture]))->profile_picture : null;
                return [
                    'id' => $rec->id,
                    'recipient_id' => $rec->recipient_id,
                    'recipient_name' => $rec->recipient ? $rec->recipient->name : 'Teammate',
                    'recipient_profile_picture' => $recipientPic,
                    'preset_type' => $rec->preset_type,
                    'message' => $rec->message,
                    'created_at' => $rec->created_at ? $rec->created_at->toISOString() : null,
                    'created_at_human' => $rec->created_at ? $rec->created_at->diffForHumans() : '',
                    'date_formatted' => $rec->created_at ? $rec->created_at->format('M d, Y') : '',
                ];
            })->values()->toArray();

            $count = count($userGivenRecs);

            return [
                'user_id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'profile_picture' => (new User(['profile_picture' => $u->profile_picture]))->profile_picture,
                'count' => (int) $count,
                'given' => (int) $count,
                'recognitions_given' => $userGivenRecs,
                'is_current_user' => (int) $u->id === (int) $userId,
            ];
        })->sortByDesc('count')->values();

        // Assign giver ranks (1-based) with tie handling
        $rankedGivers = [];
        $currentGiverRank = 0;
        $itemsAtGiverRank = 0;
        $prevGiverCount = null;

        $currentUserGivenCount = 0;
        $currentUserGiverRank = null;

        foreach ($giverMembers as $gm) {
            if ($gm['count'] > 0) {
                if ($gm['count'] !== $prevGiverCount) {
                    $currentGiverRank = $currentGiverRank + $itemsAtGiverRank + 1;
                    $itemsAtGiverRank = 0;
                    $prevGiverCount = $gm['count'];
                }
                $itemsAtGiverRank++;
                $gm['rank'] = $currentGiverRank;
            } else {
                $gm['rank'] = null;
            }

            $rankedGivers[] = $gm;

            if ($gm['user_id'] === $userId) {
                $currentUserGivenCount = $gm['count'];
                $currentUserGiverRank = $gm['rank'];
            }
        }

        // Top Givers for the card (top 5 with count > 0)
        $topGivers = collect($rankedGivers)->filter(function ($m) {
            return $m['count'] > 0;
        })->take(5)->values();

        // Attach giver metrics to personal_stats
        $currentUserStats['given'] = $currentUserGivenCount;
        $currentUserStats['giver_rank'] = $currentUserGiverRank;
        $currentUserStats['giver_rank_formatted'] = $currentUserGiverRank
            ? ($isSmallTeam ? null : "#{$currentUserGiverRank} of {$teamSize}")
            : 'Unranked';

        // --- Previous Month Winner (Receivers) ---
        $lastMonthStart = Carbon::now()->subMonth()->startOfMonth();
        $lastMonthEnd = Carbon::now()->subMonth()->endOfMonth();
        $lastMonthLabel = Carbon::now()->subMonth()->format('F Y');

        $lastMonthReceived = DB::table('recognitions')
            ->whereIn('recipient_id', $teamUserIds)
            ->whereBetween('created_at', [$lastMonthStart, $lastMonthEnd])
            ->select('recipient_id', DB::raw('count(*) as count'))
            ->groupBy('recipient_id')
            ->orderByDesc('count')
            ->first();

        $lastMonthWinner = null;
        $winnerBadgeUserIds = [];

        if ($lastMonthReceived && $lastMonthReceived->count > 0) {
            $winnerUser = $teamUsers->firstWhere('id', $lastMonthReceived->recipient_id);
            if ($winnerUser) {
                $profPic = (new User(['profile_picture' => $winnerUser->profile_picture]))->profile_picture;
                $lastMonthWinner = [
                    'id' => $winnerUser->id,
                    'user_id' => $winnerUser->id,
                    'name' => $winnerUser->name,
                    'profile_picture' => $profPic,
                    'profile_photo_url' => $profPic,
                    'count' => (int) $lastMonthReceived->count,
                    'month' => $lastMonthLabel,
                    'month_label' => $lastMonthLabel,
                ];
                $winnerBadgeUserIds[] = $winnerUser->id;
            }
        }

        // --- Previous Month Winner (Givers) ---
        $lastMonthSent = DB::table('recognitions')
            ->whereIn('sender_id', $teamUserIds)
            ->whereBetween('created_at', [$lastMonthStart, $lastMonthEnd])
            ->select('sender_id', DB::raw('count(*) as count'))
            ->groupBy('sender_id')
            ->orderByDesc('count')
            ->first();

        $lastMonthTopGiver = null;
        if ($lastMonthSent && $lastMonthSent->count > 0) {
            $giverUser = $teamUsers->firstWhere('id', $lastMonthSent->sender_id);
            if ($giverUser) {
                $profPic = (new User(['profile_picture' => $giverUser->profile_picture]))->profile_picture;
                $lastMonthTopGiver = [
                    'id' => $giverUser->id,
                    'user_id' => $giverUser->id,
                    'name' => $giverUser->name,
                    'profile_picture' => $profPic,
                    'profile_photo_url' => $profPic,
                    'count' => (int) $lastMonthSent->count,
                    'month' => $lastMonthLabel,
                    'month_label' => $lastMonthLabel,
                ];
            }
        }

        // --- Hall of Fame (Last 3 Completed Months) ---
        $hallOfFame = [];
        for ($i = 1; $i <= 3; $i++) {
            $mStart = Carbon::now()->subMonths($i)->startOfMonth();
            $mEnd = Carbon::now()->subMonths($i)->endOfMonth();
            $mLabel = Carbon::now()->subMonths($i)->format('F Y');

            $monthWinnerRecord = DB::table('recognitions')
                ->whereIn('recipient_id', $teamUserIds)
                ->whereBetween('created_at', [$mStart, $mEnd])
                ->select('recipient_id', DB::raw('count(*) as count'))
                ->groupBy('recipient_id')
                ->orderByDesc('count')
                ->first();

            if ($monthWinnerRecord && $monthWinnerRecord->count > 0) {
                $wUser = $teamUsers->firstWhere('id', $monthWinnerRecord->recipient_id);
                if ($wUser) {
                    $wProfPic = (new User(['profile_picture' => $wUser->profile_picture]))->profile_picture;
                    $hallOfFame[] = [
                        'month' => $mLabel,
                        'month_label' => $mLabel,
                        'user_id' => $wUser->id,
                        'name' => $wUser->name,
                        'profile_picture' => $wProfPic,
                        'profile_photo_url' => $wProfPic,
                        'count' => (int) $monthWinnerRecord->count,
                    ];
                }
            }
        }

        return [
            'month_label' => $currentMonthLabel,
            'current_month_label' => $currentMonthLabel,
            'is_small_team' => $isSmallTeam,
            'team_size' => $teamSize,
            'personal_stats' => $currentUserStats,
            'your_stats' => $currentUserStats,
            'last_month_winner' => $lastMonthWinner,
            'last_month_top_giver' => $lastMonthTopGiver,
            'winner_badge_user_ids' => $winnerBadgeUserIds,
            'top_receivers' => $topReceivers,
            'top_givers' => $topGivers,
            'full_board' => $rankedMembers,
            'full_board_givers' => $rankedGivers,
            'hall_of_fame' => $hallOfFame,
        ];
    }

    /**
     * Get recent public recognition activity feed for the company / team
     *
     * @param int $teamAdminId
     * @param int $limit
     * @return array
     */
    public static function getRecognitionActivityFeed($teamAdminId, $limit = 15)
    {
        $teamUsers = User::where('parent_user_id', $teamAdminId)
            ->orWhere('id', $teamAdminId)
            ->pluck('id')
            ->toArray();

        $recognitions = Recognition::with([
                'sender:id,name,email,profile_picture',
                'recipient:id,name,email,profile_picture'
            ])
            ->whereIn('sender_id', $teamUsers)
            ->orWhereIn('recipient_id', $teamUsers)
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();

        return $recognitions->map(function ($rec) {
            $senderPic = $rec->sender ? (new User(['profile_picture' => $rec->sender->profile_picture]))->profile_picture : null;
            $recipientPic = $rec->recipient ? (new User(['profile_picture' => $rec->recipient->profile_picture]))->profile_picture : null;
            $senderName = $rec->sender ? $rec->sender->name : 'Teammate';
            $recipientName = $rec->recipient ? $rec->recipient->name : 'Teammate';

            return [
                'id' => $rec->id,
                'sender_id' => $rec->sender_id,
                'sender_name' => $senderName,
                'sender_profile_picture' => $senderPic,
                'recipient_id' => $rec->recipient_id,
                'recipient_name' => $recipientName,
                'recipient_profile_picture' => $recipientPic,
                'headline' => "{$senderName} gave {$recipientName} a shoutout 👏",
                'preset_type' => $rec->preset_type,
                'message' => $rec->message,
                'created_at' => $rec->created_at ? $rec->created_at->toISOString() : null,
                'created_at_human' => $rec->created_at ? $rec->created_at->diffForHumans() : '',
                'date_formatted' => $rec->created_at ? $rec->created_at->format('M d, Y') : '',
            ];
        })->values()->toArray();
    }
}
