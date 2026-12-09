<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Candidate;
use App\Models\User;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Test;
use App\Models\CandidateAssessment;
use App\Models\CandidateFeedback;
use App\Models\CandidateRating;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;
use App\Mail\AssessmentTaskMail;
use App\Mail\CandidateRejectionMail;

use App\Services\GoogleCalendarService;
use App\Models\Interview;
use App\Mail\InterviewScheduled;
use Carbon\Carbon;
use App\Notifications\CandidateStatusChanged;
use App\Notifications\NewCandidateApplication;
use Illuminate\Support\Facades\Notification;

class RecruitmentController extends Controller
{
    public function index()
    {
        $user = auth()->user();
        $query = Department::withCount(['candidates' => function($query) {
            $query->where('is_archived', false)->where('stage', '!=', 'joined');
        }]);

        if ($user->isHOD() || $user->isManagers()) {
             $query->where('id', $user->department_id);
        }

        $departments = $query->orderBy('name', 'asc')->get();
        $rejectionTemplate = \App\Models\RejectionTemplate::where('type', 'default')->first();

        return view('recruitment.index', compact('departments', 'rejectionTemplate'));
    }

    public function department(Department $department)
    {
        $user = auth()->user();
        
        // HOD/Managers can only view their own department
        if (($user->isHOD() || $user->isManagers()) && $user->department_id != $department->id) {
            abort(403, 'Unauthorized access to this department.');
        }

        $department->load(['designations' => function($query) {
            $query->orderBy('name', 'asc')->withCount(['candidates' => function($q) { $q->active(); }]);
        }]);
        
        $designations = $department->designations;
        return view('recruitment.department', compact('department', 'designations'));
    }

    public function storeDepartment(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:departments,name',
        ]);

        Department::create([
            'name' => $request->name,
        ]);

        return redirect()->back()->with('success', 'Department created successfully.');
    }

    public function updateDepartment(Request $request, Department $department)
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:departments,name,' . $department->id,
        ]);

        $department->update([
            'name' => $request->name,
        ]);

        return redirect()->back()->with('success', 'Department updated successfully.');
    }

    public function destroyDepartment(Department $department)
    {
        if ($department->designations()->exists()) {
             return redirect()->back()->with('error', 'Cannot delete department with existing roles.');
        }

        if ($department->users()->exists()) {
            return redirect()->back()->with('error', 'Cannot delete department with existing users.');
        }

        if ($department->candidates()->exists()) {
            return redirect()->back()->with('error', 'Cannot delete department with existing candidates.');
        }
        
        $department->delete();
        return redirect()->route('recruitment.index')->with('success', 'Department deleted successfully.');
    }

    public function designation(Department $department, Designation $designation)
    {
        $user = auth()->user();
        
        // HOD/Managers can only view their own department
        if (($user->isHOD() || $user->isManagers()) && $user->department_id != $department->id) {
            abort(403, 'Unauthorized access to this department.');
        }

        $showArchived = request()->has('archived');
        // Original $query = $designation->candidates(); was here.
        
        // For candidates list
        $currentStage = request('stage', 'all');
        $search = trim(request('search', ''));
        $matchMode = request('match_mode', 'all'); // 'all' (AND) or 'any' (OR)

        // Parse search query into individual skill terms (supports comma, semicolon, or space-separated skills)
        $skillTerms = [];
        if (!empty($search)) {
            if (str_contains($search, ',') || str_contains($search, ';') || str_contains($search, '/')) {
                $rawTokens = preg_split('/[,;\/]+/', $search);
            } else {
                // If no delimiters, check if multiple words were entered (e.g. "Photoshop Illustrator")
                $words = preg_split('/\s+/', $search);
                $rawTokens = count($words) > 1 ? $words : [$search];
            }
            $skillTerms = array_values(array_filter(array_map('trim', $rawTokens)));
        }

        $query = Candidate::where('designation_id', $designation->id)
            ->where('is_archived', $showArchived);

        if ($currentStage !== 'all') {
            $query->where('stage', $currentStage);
        } elseif (!$showArchived && !request()->has('candidate_id')) {
            $query->where('stage', '!=', Candidate::STAGE_BENCHED);
        }

        if (!empty($search)) {
            $query->where(function($q) use ($search, $skillTerms, $matchMode) {
                // 1. Direct match on candidate contact details
                $q->where(function($contactQ) use ($search) {
                    $contactQ->where('name', 'like', "%{$search}%")
                             ->orWhere('email', 'like', "%{$search}%")
                             ->orWhere('phone', 'like', "%{$search}%");
                });

                // 2. Skill-based CV search in parsed_content
                if (count($skillTerms) > 1) {
                    if ($matchMode === 'any') {
                        // Match ANY skill (OR)
                        $q->orWhere(function($skillQ) use ($skillTerms) {
                            foreach ($skillTerms as $term) {
                                if (!empty($term)) {
                                    $skillQ->orWhere('parsed_content', 'like', "%{$term}%");
                                }
                            }
                        });
                    } else {
                        // Default: Match ALL skills (AND)
                        $q->orWhere(function($skillQ) use ($skillTerms) {
                            foreach ($skillTerms as $term) {
                                if (!empty($term)) {
                                    $skillQ->where('parsed_content', 'like', "%{$term}%");
                                }
                            }
                        });
                    }
                } else {
                    // Single term in parsed_content
                    $q->orWhere('parsed_content', 'like', "%{$search}%");
                }
            });
        }

        if (request()->has('candidate_id')) {
            $query->where('id', request()->candidate_id);
        }

        $candidates = $query->with(['assessments', 'interviews', 'feedbacks'])->latest()->paginate(10)->withQueryString();
        
        $stages = Candidate::stageLabels();

        $hods = User::whereIn('role', [
            User::ROLE_HOD, 
            User::ROLE_MANAGER, 
            User::ROLE_MANAGERS
        ])->get();
        
        $rejectionTemplate = \App\Models\RejectionTemplate::where('type', 'default')->first();

        $allDepartments = Department::with(['designations' => function($q) {
            $q->orderBy('name', 'asc');
        }])->orderBy('name', 'asc')->get();

        return view('recruitment.designation', compact(
            'department', 
            'designation', 
            'candidates', 
            'showArchived', 
            'hods', 
            'stages', 
            'currentStage', 
            'rejectionTemplate', 
            'allDepartments',
            'search',
            'skillTerms',
            'matchMode'
        ));
    }

    public function storeDesignation(Request $request, Department $department)
    {
        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $department->designations()->create([
            'name' => $request->name,
        ]);

        return redirect()->back()->with('success', 'Role created successfully.');
    }

    public function destroyDesignation(Designation $designation)
    {
        if ($designation->candidates()->exists()) {
            return redirect()->back()->with('error', 'Cannot delete role with existing candidates.');
        }

        $designation->delete();
        return redirect()->back()->with('success', 'Role removed successfully.');
    }

    public function updateDesignation(Request $request, Designation $designation)
    {
        if (!auth()->user()->isAdmin() && !auth()->user()->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized.');
        }

        $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $designation->update([
            'name' => $request->name,
        ]);

        return redirect()->back()->with('success', 'Role renamed successfully.');
    }

    public function create(Request $request)
    {
        $departments = Department::with('designations')->get();
        $selectedDepartmentId = $request->query('department_id');
        $selectedDesignationId = $request->query('designation_id');

        return view('recruitment.create', compact('departments', 'selectedDepartmentId', 'selectedDesignationId'));
    }
    public function store(Request $request)
    {
        // Debug logging
        Log::info('Store request data:', $request->all());

        if (!auth()->user()->isAdmin() && !auth()->user()->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }
        
        $request->validate([
            'department_id' => 'required|exists:departments,id',
            'designation_id' => 'required|exists:designations,id',
            // Name, Email, Phone are now nullable for auto-extraction
            'name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'cv' => 'required|file|mimes:pdf|max:10240', // 10MB max
        ]);

        $file = $request->file('cv');
    // Generate filename: timestamp_originalname.pdf
    $originalName = $file->getClientOriginalName();
    $timestamp = now()->format('Ymd_His');
    $filename = $timestamp . '_' . $originalName;
    
    $folder = env('FTP_CV_FOLDER', 'cvs');
    $storagePath = ($folder === '.' || empty($folder)) ? $filename : rtrim($folder, '/') . '/' . $filename;
    
    Log::info('Attempting manual FTP upload', ['path' => $storagePath, 'filename' => $filename]);
    $path = $file->storeAs('', $storagePath, 'ftp_cvs');
    
    if (!$path) {
        Log::error('Manual FTP upload failed', ['path' => $storagePath]);
    } else {
        Log::info('Manual FTP upload successful', ['path' => $path]);
    }
        
        // Auto-Extraction Logic & Full CV Text Parsing
        $name = $request->name;
        $email = $request->email;
        $phone = $request->phone;
        $parsedContent = null;

        try {
            $parser = new Parser();
            $pdf = $parser->parseFile($file->getPathname());
            $parsedContent = $pdf->getText();
            $filename = $file->getClientOriginalName();
            
            $extractedData = $this->extractCVData($parsedContent, $filename);
            
            if (empty($name)) $name = $extractedData['name'];
            if (empty($email)) $email = $extractedData['email'];
            if (empty($phone)) $phone = $extractedData['phone'];
        } catch (\Exception $e) {
            // If parsing fails, fall back to "Unknown Candidate" so we still save the file
            if (empty($name)) $name = 'Unknown Candidate'; 
            Log::error("Auto-extraction failed in store: " . $e->getMessage());
        }
        
        $designationName = Designation::find($request->designation_id)->name ?? 'Unknown';

        // Create Candidate with fallbacks to avoid SQL errors
        $candidate = Candidate::create([
            'department_id' => $request->department_id,
            'designation_id' => $request->designation_id,
            'name' => $name ?: 'Unknown Candidate', 
            'email' => $email ?: 'noemail_' . time() . '_' . rand(100, 999) . '@extraction.com',
            'phone' => $phone,
            'designation' => $designationName,
            'cv_path' => $path,
            'parsed_content' => $parsedContent,
            'stage' => 'default', 
            'status' => 'pending', 
            'hod_comment' => null,
        ]);

        // Send email notification ONLY to the central HR email address
        Notification::route('mail', 'careers@loopsintegrated.com')
            ->notify(new NewCandidateApplication($candidate));

        // In-app notification: global roles (always) + departmental roles (HOD/Managers of this dept)
        $globalRecipients = User::whereIn('role', [
            User::ROLE_SUPER_ADMIN,
            User::ROLE_HR_ADMIN,
            User::ROLE_MANAGER,
        ])->get();

        $deptRecipients = collect();
        if ($candidate->department_id) {
            $deptRecipients = User::whereIn('role', [User::ROLE_MANAGERS, User::ROLE_HOD])
                ->where('department_id', $candidate->department_id)
                ->get();
        }

        $allRecipients = $globalRecipients->concat($deptRecipients)->unique('id');
        if ($allRecipients->count() > 0) {
            Notification::send($allRecipients, new NewCandidateApplication($candidate));
        }

        return redirect()->route('recruitment.designation', [$request->department_id, $request->designation_id])
            ->with('success', 'Candidate added successfully.');
    }
    public function bulkStore(Request $request)
    {
        if (!auth()->user()->isAdmin() && !auth()->user()->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $request->validate([
            'department_id' => 'required|exists:departments,id',
            'designation_id' => 'required|exists:designations,id',
            'cvs' => 'required|array',
            'cvs.*' => 'required|file|mimes:pdf|max:10240',
        ]);

        $processedCount = 0;
        $failedCount = 0;
        $designationName = Designation::find($request->designation_id)->name ?? 'Unknown';

        foreach ($request->file('cvs') as $file) {
            try {
            // Generate filename: timestamp_originalname.pdf
            $originalName = $file->getClientOriginalName();
            $timestamp = now()->format('Ymd_His');
            $filename = $timestamp . '_' . $originalName;
            
            $folder = env('FTP_CV_FOLDER', 'cvs');
            $storagePath = ($folder === '.' || empty($folder)) ? $filename : rtrim($folder, '/') . '/' . $filename;
            
            Log::info('Attempting bulk FTP upload', ['path' => $storagePath, 'filename' => $filename]);
            $path = $file->storeAs('', $storagePath, 'ftp_cvs');
            
            if (!$path) {
                Log::error('Bulk FTP upload failed', ['path' => $storagePath]);
            } else {
                Log::info('Bulk FTP upload successful', ['path' => $path]);
            }
                
                // Extract data
                $parser = new Parser();
                $pdf = $parser->parseFile($file->getPathname());
                $text = $pdf->getText();
                $filename = $file->getClientOriginalName();
                
                $extractedData = $this->extractCVData($text, $filename);
                
                // Create candidate with fallbacks
                $candidate = Candidate::create([
                    'department_id' => $request->department_id,
                    'designation_id' => $request->designation_id,
                    'name' => $extractedData['name'] ?: 'Unknown Candidate',
                    'email' => $extractedData['email'] ?: 'noemail_' . time() . '_' . rand(100, 999) . '@extraction.com',
                    'phone' => $extractedData['phone'],
                    'designation' => $designationName,
                    'cv_path' => $path,
                    'parsed_content' => $text,
                    'stage' => 'default',
                    'status' => 'pending',
                ]);
                
                // Send email notification ONLY to the central HR email address
                Notification::route('mail', 'careers@loopsintegrated.com')
                    ->notify(new NewCandidateApplication($candidate));

                // In-app notification: global roles (always) + departmental roles (HOD/Managers of this dept)
                $globalRecipients = User::whereIn('role', [
                    User::ROLE_SUPER_ADMIN,
                    User::ROLE_HR_ADMIN,
                    User::ROLE_MANAGER,
                ])->get();

                $deptRecipients = collect();
                if ($candidate->department_id) {
                    $deptRecipients = User::whereIn('role', [User::ROLE_MANAGERS, User::ROLE_HOD])
                        ->where('department_id', $candidate->department_id)
                        ->get();
                }

                $allRecipients = $globalRecipients->concat($deptRecipients)->unique('id');
                if ($allRecipients->count() > 0) {
                    Notification::send($allRecipients, new NewCandidateApplication($candidate));
                }
                
                $processedCount++;
            } catch (\Exception $e) {
                Log::error("Bulk upload failed for file {$file->getClientOriginalName()}: " . $e->getMessage());
                $failedCount++;
            }
        }

        return redirect()->route('recruitment.designation', [$request->department_id, $request->designation_id])
            ->with('success', "Bulk upload complete. Processed: $processedCount, Failed: $failedCount");
    }


    public function updateCandidate(Request $request, Candidate $candidate)
    {
        $user = auth()->user();
        
        // HOD, General Managers, and Operations Manager can only edit 'rating', 'hod_comment', and 'stage' values
        if ($user->isHOD() || $user->isManagers() || $user->isManager()) {
             // HOD and General Managers must belong to the same department
             if (($user->isHOD() || $user->isManagers()) && $candidate->department_id != $user->department_id) {
                 return response()->json(['error' => 'Unauthorized: Candidate not in your department'], 403);
             }

             // Allow rating, hod_comment, and stage
             if (!in_array($request->field, ['rating', 'hod_comment', 'stage'])) {
                 return response()->json(['error' => 'Unauthorized: You can only edit Rating, Feedback, and Stage'], 403);
             }

             // If editing stage, restrict to specific values (Operations Manager and HOD have no stage restrictions)
             if ($request->field === 'stage' && !$user->isManager() && !$user->isHOD()) {
                 $allowedStages = ['shortlisted', '1st_interview', '2nd_interview', 'benched', 'rejected'];
                 $normalizedValue = strtolower(str_replace(' ', '_', trim($request->value)));
                 
                 if (!in_array($normalizedValue, $allowedStages)) {
                     return response()->json(['error' => 'You can only set stage to: Shortlisted, 1st Interview, 2nd Interview, Benched, or Rejected'], 403);
                 }
             }
        }

        // Only Super Admin, HR Admin, HOD, General Managers, and Operations Manager have access
        if (!$user->isAdmin() && !$user->isHR() && !$user->isHOD() && !$user->isManagers() && !$user->isManager()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'field' => 'required|in:designation,stage,hod_comment,name,email,phone,rating,expected_salary,portfolio',
            'value' => 'nullable|string|max:1000',
        ]);

        $field = $request->field;
        $value = $request->value;

        // Validation for rating (1-5)
        if ($field === 'rating' && !empty($value)) {
            if (!is_numeric($value) || $value < 1 || $value > 5) {
                return response()->json(['error' => 'Rating must be between 1 and 5'], 422);
            }
        }

        // Normalize stage values (convert spaces to underscores and lowercase)
        if ($field === 'stage') {
            $value = strtolower(str_replace(' ', '_', trim($value)));
            
            $validStages = array_keys(Candidate::stageLabels());
            if (!in_array($value, $validStages)) {
                return response()->json(['error' => 'Invalid stage value'], 422);
            }

            $mandatoryRatingStages = ['2nd_interview', 'offer_sent', 'offer_accepted', 'joined'];

            if (in_array($value, $mandatoryRatingStages) && !$candidate->hasRating()) {
                $stageLabels = [
                    '2nd_interview' => '2nd Interview',
                    'offer_sent' => 'Offer Sent',
                    'offer_accepted' => 'Offer Accepted',
                    'joined' => 'Joined',
                ];
                $targetLabel = $stageLabels[$value] ?? str_replace('_', ' ', $value);
                return response()->json([
                    'error' => "A candidate rating is required before changing stage to {$targetLabel}."
                ], 422);
            }

            // Preserve previous stage when moving into Benched; clear when moving out
            if ($value === Candidate::STAGE_BENCHED) {
                if ($candidate->stage !== Candidate::STAGE_BENCHED) {
                    $candidate->previous_stage = $candidate->stage ?: 'default';
                }
            } else {
                $candidate->previous_stage = null;
            }

            // Highlight unread indicator when test is received
            if ($value === 'test_received') {
                $candidate->is_cv_unread = true;
            }

            // Time-to-Hire Logic
            if (in_array($value, ['joined', 'rejected', 'offer_accepted'])) {
                $candidate->finalized_at = now();
            } else {
                $candidate->finalized_at = null;
            }
        }

        $candidate->$field = $value;
        $candidate->save();

        // Notification Logic
        if ($field === 'stage' && ($user->isManager() || $user->isManagers() || $user->isHOD())) {
            $status = $value;
            $changerName = $user->name;
            
            // Get HR Admins and Super Admins
            $admins = User::whereIn('role', [User::ROLE_SUPER_ADMIN, User::ROLE_HR_ADMIN])->get();
            
            if ($admins->count() > 0) {
                Notification::send($admins, new CandidateStatusChanged($candidate, $status, $changerName));
            }
        }

        // Calculate Pipeline Time for dynamic UI update
        $pipelineHtml = '';
        if ($candidate->finalized_at) {
            $diff = $candidate->created_at->diffForHumans($candidate->finalized_at, true);
            if (in_array($candidate->stage, ['joined', 'offer_accepted'])) {
                $pipelineHtml = '<span class="text-[8px] uppercase tracking-wide font-bold text-brand-teal">Hired</span><span class="text-[10px] font-bold text-slate-700 dark:text-white">' . $diff . '</span>';
            } elseif ($candidate->stage == 'rejected') {
                $pipelineHtml = '<span class="text-[8px] uppercase tracking-wide font-bold text-red-500">Rejected</span><span class="text-[10px] font-bold text-red-700 dark:text-red-400">' . $diff . '</span>';
            } else {
                $pipelineHtml = '<span class="text-[8px] uppercase tracking-wide font-bold text-slate-400">Closed</span><span class="text-[10px] font-bold text-slate-500 dark:text-slate-400">' . $diff . '</span>';
            }
        } elseif ($candidate->stage === Candidate::STAGE_BENCHED) {
            $diff = $candidate->created_at->diffForHumans(null, true);
            $pipelineHtml = '<span class="text-[8px] uppercase tracking-wide font-bold text-amber-500">Benched</span><span class="text-[10px] font-bold text-amber-600 dark:text-amber-400">' . $diff . '</span>';
        } else {
            $diff = $candidate->created_at->diffForHumans(null, true);
            $pipelineHtml = '<span class="text-[8px] uppercase tracking-wide font-bold text-slate-400">Active</span><span class="text-[10px] font-bold text-slate-500 dark:text-slate-400">' . $diff . '</span>';
        }

        $stageLabels = Candidate::stageLabels();
        $previousStageLabel = $candidate->previous_stage
            ? ($stageLabels[$candidate->previous_stage] ?? ucwords(str_replace('_', ' ', $candidate->previous_stage)))
            : null;

        return response()->json([
            'success' => true,
            'message' => ucfirst(str_replace('_', ' ', $field)) . ' updated successfully',
            'value' => $value,
            'previous_stage' => $candidate->previous_stage,
            'previous_stage_label' => $previousStageLabel,
            'is_cv_unread' => (bool) $candidate->is_cv_unread,
            'pipeline_html' => $pipelineHtml
        ]);
    }

    /**
     * Manually toggle the unread CV indicator dot for a candidate.
     */
    public function toggleCvUnread(Request $request, Candidate $candidate)
    {
        $user = auth()->user();

        if (!$user->isAdmin() && !$user->isHR() && !$user->isHOD() && !$user->isManagers() && !$user->isManager()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        if (($user->isHOD() || $user->isManagers()) && $candidate->department_id != $user->department_id) {
            return response()->json(['error' => 'Unauthorized: Candidate not in your department'], 403);
        }

        $nextState = $request->has('is_cv_unread')
            ? $request->boolean('is_cv_unread')
            : !$candidate->is_cv_unread;

        $candidate->update(['is_cv_unread' => $nextState]);

        return response()->json([
            'success' => true,
            'is_cv_unread' => (bool) $candidate->is_cv_unread,
        ]);
    }

    public function archiveCandidate(Candidate $candidate)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $candidate->update(['is_archived' => true]);
        return redirect()->back()->with('success', 'Candidate archived successfully.');
    }

    public function unarchiveCandidate(Candidate $candidate)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $candidate->update(['is_archived' => false]);
        return redirect()->back()->with('success', 'Candidate restored from archive.');
    }

    public function transferCandidate(Request $request, Candidate $candidate)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
            }
            return redirect()->back()->with('error', 'Unauthorized action.');
        }

        $request->validate([
            'target_designation_id' => 'required|exists:designations,id',
            'note' => 'nullable|string|max:500',
        ]);

        $targetDesignation = Designation::with('department')->findOrFail($request->target_designation_id);

        if ($candidate->designation_id == $targetDesignation->id) {
            $msg = 'Candidate is already enrolled in this recruitment.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->back()->with('error', $msg);
        }

        $oldRole = $candidate->designation ?? optional($candidate->designation()->first())->name ?? 'Current Role';
        $oldDept = optional($candidate->department)->name ?? '';

        $candidate->update([
            'designation_id' => $targetDesignation->id,
            'department_id' => $targetDesignation->department_id,
            'designation' => $targetDesignation->name,
            'stage' => 'default',
            'previous_stage' => null,
            'finalized_at' => null,
        ]);

        $feedbackText = "Transferred from '{$oldRole}'" . ($oldDept ? " ({$oldDept})" : "") . " to '{$targetDesignation->name}' (" . ($targetDesignation->department->name ?? '') . ") by {$user->name}";
        if ($request->filled('note')) {
            $feedbackText .= " — Note: " . trim($request->note);
        }

        $candidate->feedbacks()->create([
            'user_id' => $user->id,
            'feedback' => $feedbackText,
        ]);

        $successMessage = "Candidate '{$candidate->name}' successfully transferred to {$targetDesignation->name} (" . ($targetDesignation->department->name ?? '') . ").";

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => $successMessage,
                'target_url' => route('recruitment.designation', [$targetDesignation->department_id, $targetDesignation->id]),
            ]);
        }

        return redirect()->back()->with('success', $successMessage);
    }

    public function bulkTransfer(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Unauthorized access.'], 403);
            }
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $candidateIds = $request->input('selected_candidates') ?? $request->input('candidate_ids', []);

        $request->merge(['candidate_ids_check' => $candidateIds]);
        $request->validate([
            'candidate_ids_check' => 'required|array|min:1',
            'candidate_ids_check.*' => 'exists:candidates,id',
            'target_designation_id' => 'required|exists:designations,id',
            'note' => 'nullable|string|max:500',
        ]);

        $targetDesignation = Designation::with('department')->findOrFail($request->target_designation_id);
        $candidates = Candidate::whereIn('id', $candidateIds)->get();

        $transferredCount = 0;
        foreach ($candidates as $candidate) {
            if ($candidate->designation_id == $targetDesignation->id) {
                continue;
            }

            $oldRole = $candidate->designation ?? optional($candidate->designation()->first())->name ?? 'Current Role';
            $oldDept = optional($candidate->department)->name ?? '';

            $candidate->update([
                'designation_id' => $targetDesignation->id,
                'department_id' => $targetDesignation->department_id,
                'designation' => $targetDesignation->name,
                'stage' => 'default',
                'previous_stage' => null,
                'finalized_at' => null,
            ]);

            $feedbackText = "Transferred from '{$oldRole}'" . ($oldDept ? " ({$oldDept})" : "") . " to '{$targetDesignation->name}' (" . ($targetDesignation->department->name ?? '') . ") by {$user->name}";
            if ($request->filled('note')) {
                $feedbackText .= " — Note: " . trim($request->note);
            }

            $candidate->feedbacks()->create([
                'user_id' => $user->id,
                'feedback' => $feedbackText,
            ]);

            $transferredCount++;
        }

        $successMessage = "Successfully transferred {$transferredCount} " . Str::plural('candidate', $transferredCount) . " to {$targetDesignation->name} (" . ($targetDesignation->department->name ?? '') . ").";

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => $successMessage,
                'target_url' => route('recruitment.designation', [$targetDesignation->department_id, $targetDesignation->id]),
            ]);
        }

        return redirect()->back()->with('success', $successMessage);
    }

    public function bulkArchive(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $request->validate([
            'selected_candidates' => 'required|array',
            'selected_candidates.*' => 'exists:candidates,id',
        ]);

        Candidate::whereIn('id', $request->selected_candidates)->update(['is_archived' => true]);

        return redirect()->back()->with('success', 'Selected candidates archived successfully.');
    }

    public function bulkUnarchive(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $request->validate([
            'selected_candidates' => 'required|array',
            'selected_candidates.*' => 'exists:candidates,id',
        ]);

        Candidate::whereIn('id', $request->selected_candidates)->update(['is_archived' => false]);

        return redirect()->back()->with('success', 'Selected candidates restored from archive.');
    }

    public function bulkDestroy(Request $request)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !$user->isHR()) {
            return redirect()->back()->with('error', 'Unauthorized access.');
        }

        $request->validate([
            'selected_candidates' => 'required|array',
            'selected_candidates.*' => 'exists:candidates,id',
        ]);

        // Get candidates to delete their CV files
        $candidates = Candidate::whereIn('id', $request->selected_candidates)->get();
        
        // Delete CV files from FTP server
        foreach ($candidates as $candidate) {
            if ($candidate->cv_path) {
                try {
                    Storage::disk('ftp_cvs')->delete($candidate->cv_path);
                } catch (\Exception $e) {
                    Log::warning("Failed to delete CV file: {$candidate->cv_path}. Error: " . $e->getMessage());
                }
            }
        }

        // Delete candidate records
        Candidate::whereIn('id', $request->selected_candidates)->delete();

        return redirect()->back()->with('success', 'Selected candidates and their CVs deleted permanently.');
    }

    public function toggleDesignationStatus(Designation $designation)
    {
        $user = auth()->user();

        if (!$user->isAdmin() && !$user->isHR()) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $designation->is_active = !$designation->is_active;
        $designation->save();

        return response()->json([
            'success' => true,
            'is_active' => $designation->is_active,
            'message' => 'Status updated successfully'
        ]);
    }
    public function previewCV(Request $request)
    {
        $request->validate([
            'cv' => 'required|file|mimes:pdf|max:10240',
        ]);

        $file = $request->file('cv');
        
        try {
            // Parse PDF content
            $parser = new Parser();
            $pdf = $parser->parseFile($file->getPathname());
            $text = $pdf->getText();
            $filename = $file->getClientOriginalName();

            // Extract data
            $extractedData = $this->extractCVData($text, $filename);

            return response()->json([
                'success' => true,
                'data' => $extractedData
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to parse CV: ' . $e->getMessage()
            ], 422);
        }
    }

    /**
     * Extract name, email, and phone from CV text
     */
    private function extractCVData($text, $filename = null)
    {
        $name = 'Candidate'; // Fallback
        $email = null;
        $phone = null;

        // Clean text - standardizing newlines
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        
        // Try to identify a contact section for better proximity detection
        $contactHeaders = ['contact', 'info', 'personal', 'reach me', 'get in touch', 'details'];
        $bestSection = $text; // Default to whole text
        
        foreach ($contactHeaders as $header) {
            if (preg_match('/(?:\b' . $header . '\b)[\s:]*([\s\S]{1,500})/i', $text, $matches)) {
                $bestSection = $matches[1];
                break;
            }
        }

        // Extract Email - Greedy match for email patterns
        // Added robustness for potential spaces or strange formatting from PDF parsers
        $emailPattern = '/[a-zA-Z0-9._%+-]+(?:\s*@\s*|\s+@\s+)[a-zA-Z0-9.-]+\s*\.\s*[a-zA-Z]{2,}/';
        $standardEmailPattern = '/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/';
        
        if (preg_match($standardEmailPattern, $bestSection, $matches)) {
            $email = $matches[0];
        } elseif (preg_match($standardEmailPattern, $text, $matches)) {
            $email = $matches[0];
        } elseif (preg_match($emailPattern, $bestSection, $matches)) {
            // If we found a spaced email, clean it
            $email = str_replace(' ', '', $matches[0]);
        }

        // Extract Phone
        $phonePatterns = [
            '/\+91[\s-]?\d{10}/',                                      // +91 9876543210
            '/\+\d{1,3}[\s.-]?\(?\d{2,4}\)?[\s.-]?\d{3,4}[\s.-]?\d{4}/', // International
            '/\b\d{3}[\s.-]?\d{4}[\s.-]?\d{3,4}\b/',                   // 077 1876 513 or 0771876513
            '/\b\d{2}[\s.-]?\d{3}[\s.-]?\d{4}\b/',                     // 01 234 5678
            '/\(?0\)?[\s-]?\d{10}/',                                  // (0) 9876543210
            '/\d{10}/',                                               // 9876543210
            '/\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}/',                 // (555) 123-4567
        ];

        // Search in best section first
        foreach ($phonePatterns as $pattern) {
            if (preg_match($pattern, $bestSection, $matches)) {
                $phone = trim($matches[0]);
                break;
            }
        }

        // Fallback to whole text if not found in section
        if (!$phone) {
            foreach ($phonePatterns as $pattern) {
                if (preg_match($pattern, $text, $matches)) {
                    $phone = trim($matches[0]);
                    break;
                }
            }
        }

        // Extract Name
        $name = $this->extractName($text, $email, $phone, $filename);

        return [
            'name' => $name,
            'email' => $email,
            'phone' => $phone
        ];
    }

    private function extractName($text, $email = null, $phone = null, $filename = null)
    {
        $lines = explode("\n", $text);
        
        // Words that indicate this line is NOT a name (Headers, Labels, etc.)
        $ignoreWords = [
            'resume', 'cv', 'curriculum', 'vitae', 'profile', 'summary', 'objective', 
            'experience', 'work', 'education', 'skills', 'projects', 'languages', 
            'contact', 'reference', 'declaration', 'name', 'email', 'phone', 'address',
            'mobile', 'date', 'place', 'page', 'dob', 'gender', 'nationality',
            'marital', 'status', 'father', 'mother', 'hobbies', 'interests',
            'personal', 'details', 'information', 'history', 'competencies',
            'about', 'me', 'bio', 'availability', 'professional', 'highlights', 'overview'
        ];

        // Words that indicate an Organization/Institution (NOT a person name)
        $organizationKeywords = [
            'university', 'college', 'school', 'institute', 'academy', 'campus',
            'pvt', 'ltd', 'limited', 'private', 'corp', 'corporation', 'inc',
            'company', 'technologies', 'solutions', 'systems', 'services',
            'group', 'foundation', 'trust', 'association', 'society'
        ];

        // Explicit Prefixes to check for first
        $prefixes = ['name:', 'candidate name:', 'full name:', 'applicant:'];

        // Job Titles to ignore
        $designationKeywords = [
            'engineer', 'developer', 'designer', 'manager', 'director', 'executive',
            'analyst', 'consultant', 'specialist', 'coordinator', 'administrator',
            'assistant', 'associate', 'lead', 'senior', 'junior', 'intern', 'trainee',
            'architect', 'programmer', 'technician', 'officer', 'supervisor',
            'head', 'chief', 'president', 'ceo', 'cto', 'cfo', 'coo', 'hr',
            'sales', 'marketing', 'operations', 'finance', 'writer',
            'agent', 'real', 'estate', 'broker', 'representative', 'expert',
            'secretary', 'clerk', 'admin'
        ];

        $candidates = [];

        $count = count($lines);
        for ($index = 0; $index < $count; $index++) {
            $line = trim($lines[$index]);
            if (empty($line)) continue;

             // 1. Explicit Label Check (Highest Priority)
            $lowerLine = strtolower($line);
            foreach ($prefixes as $prefix) {
                if (strpos($lowerLine, $prefix) === 0) {
                    $potentialName = trim(substr($line, strlen($prefix)));
                    if (str_word_count($potentialName) >= 2 && !preg_match('/@/', $potentialName)) {
                        return $potentialName;
                    }
                }
            }

            // Stop guessing after first page-ish (40 lines)
            if ($index > 40) break;

            // Skip if it is the email or phone line
            if ($email && strpos($line, $email) !== false) continue;
            if ($phone && strpos($line, $phone) !== false) continue;

            // Cleanup line (Added underscore and more aggressive cleanup)
            $cleanLine = trim($line, " -|/,\t\n\r_");
            
            // Fix Spaced Out Names (e.g., "C O N N O R")
            // If the line consists of single letters separated by spaces, collapse them.
            if (preg_match('/^([A-Z]\s)+[A-Z]$/', $cleanLine)) {
                $collapsed = str_replace(' ', '', $cleanLine);
                // "CONNORHAMILTON" -> This loses the space between first/last name if it was "C O N N O R   H A M I L T O N"
                // Better approach: Collapse single letter sequences, but keep wider spaces?
                // For simplicity, let's just use the original line for now, but count it differently?
                // Actually, pure "C O N N O R" is hard to distinguish from random letters. 
                // Let's try to collapsing it and see if it looks like a name.
                // Assuming "C O N N O R  H A M I L T O N" usually has double spaces or just consistent single spaces.
                // Let's treat it as a strong candidate if it collapses to something clean.
                // A better REGEX for "Spaced Caps"
                 $score = 0;
                 $score += (40 - $index);
                 $score += 20; // Very stylistic, likely a header name
                 $candidates[] = ['text' => $cleanLine, 'score' => $score];
                 continue; // Don't process this line further
            }

            // Skip short/long lines
            if (strlen($cleanLine) < 2 || strlen($cleanLine) > 50) continue;

            // Skip if contains numbers (Names usually don't have numbers)
            if (preg_match('/[0-9]/', $cleanLine)) continue;

            // Check if line should be ignored
            if ($this->shouldIgnoreLine($cleanLine, $ignoreWords, $organizationKeywords, $designationKeywords)) {
                continue;
            }

            // Check for Merging with Next Line (Fix for "Isabel" \n "Schumacher")
            // If current line is 1 word, and next line is 1 word, and both look like names -> Merge
            $wordCount = str_word_count($cleanLine);
            $mergedName = null;
            
            if ($wordCount == 1 && $index + 1 < $count) {
                $nextLine = trim($lines[$index + 1], " -|/,\t\n\r");
                if (!empty($nextLine) && !preg_match('/[0-9]/', $nextLine)) {
                     // Check if next line is also valid name part
                     if (!$this->shouldIgnoreLine($nextLine, $ignoreWords, $organizationKeywords, $designationKeywords)) {
                         $nextWordCount = str_word_count($nextLine);
                         if ($nextWordCount == 1) {
                             // potential merge
                             $mergedName = $cleanLine . ' ' . $nextLine;
                         }
                     }
                }
            }

            // Candidates to score: either the single line, OR the merged line (if valid)
            // We prioritize the merged one if it exists and looks like Title Case
            $candidatesToScore = [];
            
            if ($mergedName) {
                 $candidatesToScore[] = $mergedName;
            }
            // Also consider the single line (in case it's just "Isabel" or "Connor Hamilton" as one line)
            $candidatesToScore[] = $cleanLine;

            foreach ($candidatesToScore as $textCandidate) {
                 $cWordCount = str_word_count($textCandidate);
                 
                 // Handle "C O N N O R H A M I L T O N" case where word count might be high due to spaces
                 // If there are many single characters, skip word count check
                 $singleChars = preg_match_all('/[A-Z]\b/', $textCandidate);
                 if ($singleChars > 3 && $cWordCount > 4) {
                     // This is likely a spaced out name that wasn't caught by the simplistic regex above
                     // Let's assume valid
                 } else {
                     // Normal Word Count Check: Min words 1, Max 4
                     if ($cWordCount < 1 || $cWordCount > 4) continue;
                 }

                 // Scoring
                 $score = 0;
                 
                 // Position: Higher is better (HEAVILY favored now for top lines)
                 // Lines 0-2 get massive boost because "Title is Name"
                 if ($index < 3) {
                     $score += 50; 
                     $score += (40 - $index) * 2;
                 } else {
                     $score += (40 - $index);
                 }

                 // Merged bonus?
                 if ($textCandidate === $mergedName) $score += 15;

                 // Capitalization
                 if (preg_match('/^[A-Z][a-z]+(\s+[A-Z][a-z]+)+$/', $textCandidate)) {
                    $score += 20; // Title Case "John Doe"
                 } elseif (preg_match('/^[A-Z][a-z]+$/', $textCandidate)) {
                    $score += 10; // Single Title Case "John"
                 } elseif (preg_match('/^[A-Z\s\.]+$/', $textCandidate)) {
                    $score += 15; // ALL CAPS or SPACED CAPS
                 } else {
                    $score -= 10;
                 }
                 
                 $candidates[] = ['text' => $textCandidate, 'score' => $score];
            }
        }


        // Add Filename as a Candidate
        if ($filename) {
            // Remove extension
            $nameFromFilename = pathinfo($filename, PATHINFO_FILENAME);
            // Replace separators with spaces
            $nameFromFilename = str_replace(['_', '-', '.'], ' ', $nameFromFilename);
            // Remove common words and symbols
            $nameFromFilename = preg_replace('/\((.*?)\)/', '', $nameFromFilename); // Remove items in brackets
            $nameFromFilename = preg_replace('/\b(resume|cv|pdf|doc|docx)\b/i', '', $nameFromFilename);
            $nameFromFilename = trim(preg_replace('/\s+/', ' ', $nameFromFilename));
            
            // Check if valid name style
            if (str_word_count($nameFromFilename) >= 1 && !preg_match('/[0-9]/', $nameFromFilename)) {
                 // Give it a decent fallback score (45), but let actual text win if it's really good (score > 50)
                 // But if text is weak or non-existent, filename wins.
                 $candidates[] = ['text' => ucwords($nameFromFilename), 'score' => 45];
            }
        }

        // Return best candidate
        if (!empty($candidates)) {
             usort($candidates, function($a, $b) {
                return $b['score'] - $a['score'];
            });
            $bestName = $candidates[0]['text'];
            
            // Final Cleanup: Remove common clutter words that might have slipped through
            $bestName = preg_replace('/\((.*?)\)/', '', $bestName); 
            $bestName = preg_replace('/\b(resume|cv|pdf|doc|docx)\b/i', '', $bestName);
            $bestName = trim(preg_replace('/\s+/', ' ', $bestName));
            
            return ucwords(strtolower($bestName));
        }

        return 'Candidate';
    }

    private function shouldIgnoreLine($line, $ignoreWords, $orgKeywords, $designationKeywords) {
        // Check ignore words
        foreach ($ignoreWords as $word) {
            if (stripos($line, $word) !== false) return true;
        }
        // Check Org keywords
        foreach ($orgKeywords as $word) {
            if (stripos($line, $word) !== false) return true;
        }
        // Check Designation keywords
        foreach ($designationKeywords as $word) {
            if (stripos($line, $word) !== false) return true;
        }
    }

    public function getTests()
    {
        return response()->json(Test::all());
    }

    public function sendAssessment(Request $request, Candidate $candidate)
    {
        $request->validate([
            'test_id' => 'required|exists:tests,id',
        ]);

        $test = Test::findOrFail($request->test_id);
        $token = Str::random(32);

        // Create Assessment Record
        $assessment = CandidateAssessment::create([
            'candidate_id' => $candidate->id,
            'test_id' => $test->id,
            'status' => 'Sent',
            'sent_at' => now(),
            'token' => $token
        ]);

        // Generate Dynamic Link
        $uploadLink = route('assessment.show', ['token' => $token]);

        // Personalize Greeting and Replace Link
        $emailContent = str_replace('Dear Candidate', 'Dear ' . $candidate->first_name, $test->content);
        
        // Remove the placeholder from content as it will be in the CTA button instead
        $emailContent = str_replace('[Insert Upload Link Here]', '', $emailContent);

        // Send Email
        Mail::to($candidate->email)
            ->send(new AssessmentTaskMail($test->subject, $emailContent, auth()->user()->email, $uploadLink, $test->attachment_path));

        // Update Candidate Status
        $candidate->update([
            'status' => 'Assessment Sent',
            'stage' => 'test_sent',
            'previous_stage' => null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Assessment sent successfully'
        ]);
    }

    public function sendRejection(Request $request, Candidate $candidate)
    {
        if (!auth()->user()->isAdmin() && !auth()->user()->isHR()) {
            return response()->json(['error' => 'Unauthorized access.'], 403);
        }

        // Send Email
        $message = $request->input('rejection_message');
        Mail::to($candidate->email)
            ->send(new CandidateRejectionMail($candidate->first_name, $message));

        // Update Candidate Status
        $candidate->update([
            'status' => 'Rejected',
            'stage' => 'rejected',
            'previous_stage' => null,
            'finalized_at' => now()
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Rejection email sent successfully'
        ]);
    }
    public function scheduleInterview(Request $request)
    {
        $request->validate([
            'candidate_id' => 'required|exists:candidates,id',
            'scheduled_at' => 'required|date',
            'duration' => 'required|integer',
            'interviewer_ids' => 'required|array',
            'interviewer_ids.*' => 'exists:users,id',
        ]);

        $candidate = Candidate::findOrFail($request->candidate_id);
        $interviewerIds = $request->interviewer_ids;
        $interviewers = User::whereIn('id', $interviewerIds)->get();
        
        $scheduledAt = Carbon::parse($request->scheduled_at);
        $endTime = $scheduledAt->copy()->addMinutes((int) $request->duration);

        // Attendees
        $attendees = [];
        $addedEmails = [];

        $addAttendee = function ($email, $optional = false) use (&$attendees, &$addedEmails) {
            if (!$email) {
                return;
            }
            $email = trim(strtolower($email));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return;
            }
            // Skip invalid/un-routable dummy domains like @loopshr.com or admin@loopshr.com
            if (str_ends_with($email, '@loopshr.com') || $email === 'admin@loopshr.com') {
                return;
            }
            if (in_array($email, $addedEmails)) {
                return;
            }

            $addedEmails[] = $email;
            $item = ['email' => $email];
            if ($optional) {
                $item['optional'] = true;
            }
            $attendees[] = $item;
        };

        // Add Candidate
        $addAttendee($candidate->email);

        // Add Interviewers
        foreach ($interviewers as $interviewer) {
            $addAttendee($interviewer->email);
        }

        // Add HR Email (from SMTP config)
        $hrEmail = config('mail.from.address');
        if ($hrEmail) {
            $addAttendee($hrEmail);
        }

        // Add Current User (Organizer)
        $currentUserEmail = auth()->user()->email;
        $addAttendee($currentUserEmail);

        // Add Guests
        $guests = array_map('trim', explode(',', $request->additional_guests ?? ''));
        foreach ($guests as $guest) {
            $addAttendee($guest, true);
        }

        $googleService = new GoogleCalendarService();
        
        try {
            $resumeLink = $candidate->cv_path ? rtrim(config('filesystems.disks.ftp_cvs.url'), '/') . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($candidate->cv_path, '/')))) : 'Not available';
            $designationName = $candidate->designation->name ?? $candidate->designation ?? 'Potential Hire';
            
            $interviewerNames = $interviewers->pluck('name')->implode(', ');
            
            $summary = "Interview: " . $candidate->name . " - " . $designationName;
            
            $customMessage = $request->input('custom_message');
            $customMessagePart = $customMessage ? $customMessage . "\n\n--------------------------\n\n" : "";

            $description = $customMessagePart . 
                          "Dear {$candidate->first_name},\n\n" .
                          "We are pleased to invite you to an interview for the above mentioned vacancy ({$designationName}) at Loops Integrated. Please find the link to the office location below.\n\n" .
                          "https://maps.app.goo.gl/X9Z2b3xaEZS4FTr7A\n\n" .
                          "Should you have any questions or concerns, please do not hesitate to contact me.\n\n" .
                          "Thank you, and we look forward to meeting you.\n\n\n" .
                          "Regards,\n" .
                          "Loops HR\n\n" .
                          "+94757667686 | +94112081689\n" .
                          "www.loopsintegrated.com\n" .
                          "2B, Sulaiman Terrace, Colombo 05,\n" .
                          "Sri Lanka.\n\n" .
                          "--------------------------\n" .
                          "Interviewer reference:\n" .
                          "Interviewers: {$interviewerNames}\n" .
                          "Resume Link: " . $resumeLink . ($candidate->portfolio ? "\nPortfolio Link: " . $candidate->portfolio : "");

            $eventData = $googleService->createMeetEvent([
                'summary' => $summary,
                'description' => $description,
                'start_time' => $scheduledAt->toIso8601String(),
                'end_time' => $endTime->toIso8601String(),
                'attendees' => $attendees,
            ]);

            $interview = Interview::create([
                'candidate_id' => $candidate->id,
                'hod_id' => $interviewerIds[0], // Primary interviewer
                'scheduled_at' => $scheduledAt,
                'duration' => $request->duration,
                'meet_link' => $eventData['hangoutLink'],
                'google_event_id' => $eventData['eventId'],
                'additional_guests' => $request->additional_guests,
            ]);

            // Sync all interviewers to pivot table
            $interview->interviewers()->sync($interviewerIds);

            // Update candidate stage ONLY if they haven't reached interview stage yet
        $earlyStages = ['default', 'shortlisted', 'test_sent', 'test_received'];
        if (in_array($candidate->stage, $earlyStages)) {
            $candidate->update([
                'stage' => '1st_interview', 
                'status' => 'Interview Scheduled'
            ]);
        }

            // Note: Manual email sending is disabled because Google Calendar sends the "proper" invitation
            // with RSVP buttons when 'sendUpdates' is set to 'all' in GoogleCalendarService.
            // This prevents candidates from receiving duplicate emails.

            return redirect()->back()->with('success', "Interview scheduled! Proper Google invitation sent to all participants.");

        } catch (\Exception $e) {
            
            return redirect()->back()->with('error', 'Failed to schedule: ' . $e->getMessage());
        }
    }

    public function checkAvailability(Request $request)
    {
        $request->validate([
            'hod_id' => 'required|exists:users,id',
            'date' => 'required|date',
        ]);

        $hod = User::findOrFail($request->hod_id);
        
        // Define range: The whole day selected (00:00 to 23:59)
        $date = Carbon::parse($request->date); // Local time
        $startOfDay = $date->copy()->startOfDay()->toIso8601String();
        $endOfDay = $date->copy()->endOfDay()->toIso8601String();

        $googleService = new GoogleCalendarService(); 

        if (!$googleService->isConnected()) {
             return response()->json(['error' => 'Google Calendar not connected'], 500);
        }

        try {
            $result = $googleService->getHODEvents($hod->email, $startOfDay, $endOfDay);
            return response()->json($result);
        } catch (\Exception $e) {
            Log::error("Availability Check Error: " . $e->getMessage());
            return response()->json(['error' => 'Failed to check availability: ' . $e->getMessage()], 500);
        }
    }

    public function updateDefaultRejectionTemplate(Request $request)
    {
        if (!auth()->user()->isAdmin() && !auth()->user()->isHR()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $request->validate([
            'message' => 'required|string',
        ]);

        \App\Models\RejectionTemplate::updateOrCreate(
            ['type' => 'default'],
            ['content' => $request->message]
        );

        return response()->json(['success' => true, 'message' => 'Template updated successfully']);
     }

     public function getFeedbacks(Candidate $candidate)
     {
         $feedbacks = $candidate->feedbacks()
             ->with('user')
             ->orderBy('created_at', 'desc')
             ->get();

         return response()->json([
             'success' => true,
             'feedbacks' => $feedbacks
         ]);
     }

     public function storeFeedback(Request $request, Candidate $candidate)
     {
         $request->validate([
             'feedback' => 'required|string|max:5000',
         ]);

         $feedback = CandidateFeedback::create([
             'candidate_id' => $candidate->id,
             'user_id' => auth()->id(),
             'feedback' => $request->feedback
         ]);

         return response()->json([
             'success' => true,
             'feedback' => $feedback->load('user'),
             'message' => 'Feedback saved successfully.'
         ]);
     }

     public function updateFeedback(Request $request, CandidateFeedback $feedback)
     {
         $user = auth()->user();
         $isSuperAdmin = $user->role === User::ROLE_SUPER_ADMIN || $user->is_super_admin;

         if (!$isSuperAdmin && $user->id !== $feedback->user_id) {
             return response()->json(['success' => false, 'error' => 'Unauthorized to edit this feedback.'], 403);
         }

         $request->validate([
             'feedback' => 'required|string|max:5000',
         ]);

         $feedback->update([
             'feedback' => $request->feedback
         ]);

         return response()->json([
             'success' => true,
             'feedback' => $feedback->load('user'),
             'message' => 'Feedback updated successfully.'
         ]);
     }

     public function destroyFeedback(CandidateFeedback $feedback)
     {
         $user = auth()->user();
         $isSuperAdmin = $user->role === User::ROLE_SUPER_ADMIN || $user->is_super_admin;

         if (!$isSuperAdmin && $user->id !== $feedback->user_id) {
             return response()->json(['success' => false, 'error' => 'Unauthorized to delete this feedback.'], 403);
         }

         $feedback->delete();

         return response()->json([
             'success' => true,
             'message' => 'Feedback deleted successfully.'
         ]);
     }

     public function getCandidateRatings(Candidate $candidate)
     {
         $candidate->load(['interviews.interviewers', 'interviews.interviewer']);
         if ($candidate->department_id) {
             $candidate->load('department');
         }

         $myRating = CandidateRating::where('candidate_id', $candidate->id)
             ->where('user_id', auth()->id())
             ->first();

         $existingRatings = CandidateRating::where('candidate_id', $candidate->id)
             ->with('user')
             ->orderBy('created_at', 'desc')
             ->get();

         $ratedUserIds = $existingRatings->pluck('user_id')->toArray();

         // Format ratings so far
         $ratingsSoFar = [];
         foreach ($existingRatings as $r) {
             $userName = $r->user ? $r->user->name : 'Unknown';
             $nameParts = explode(' ', trim($userName));
             $initials = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));

             $ratingsSoFar[] = [
                 'id' => $r->id,
                 'user_id' => $r->user_id,
                 'user_name' => $userName,
                 'initials' => $initials ?: 'U',
                 'overall_score' => (float)$r->overall_score,
                 'recommendation' => $r->recommendation,
                 'recommendation_label' => strtoupper(str_replace('_', ' ', $r->recommendation)),
                 'area_ratings' => $r->area_ratings ?? [],
                 'notes' => $r->notes,
                 'is_me' => $r->user_id === auth()->id(),
                 'status' => 'COMPLETED',
                 'rated_at' => $r->updated_at ? $r->updated_at->format('M d, Y') : null,
                 'is_edited' => $r->created_at && $r->updated_at && $r->updated_at->ne($r->created_at),
             ];
         }

         // Collect pending interviewers from interviews
         $allInterviewers = collect();
         foreach ($candidate->interviews as $interview) {
             if ($interview->interviewer) {
                 $allInterviewers->push($interview->interviewer);
             }
             foreach ($interview->interviewers as $interviewer) {
                 $allInterviewers->push($interviewer);
             }
         }
         $uniqueInterviewers = $allInterviewers->unique('id');

         foreach ($uniqueInterviewers as $interviewer) {
             if (!in_array($interviewer->id, $ratedUserIds)) {
                 $nameParts = explode(' ', trim($interviewer->name));
                 $initials = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ''));

                 $ratingsSoFar[] = [
                     'id' => null,
                     'user_id' => $interviewer->id,
                     'user_name' => $interviewer->name,
                     'initials' => $initials ?: 'U',
                     'overall_score' => null,
                     'recommendation' => 'pending',
                     'recommendation_label' => 'PENDING',
                     'area_ratings' => [],
                     'notes' => null,
                     'is_me' => $interviewer->id === auth()->id(),
                     'status' => 'PENDING'
                 ];
             }
         }

         // Current stage label
         $stageLabels = [
             Candidate::STAGE_TEST => 'Test stage',
             Candidate::STAGE_FIRST_INTERVIEW => '1st interview',
             Candidate::STAGE_SECOND_INTERVIEW => '2nd interview',
             Candidate::STAGE_OFFER_SENT => 'Offer sent',
             Candidate::STAGE_OFFER_ACCEPTED => 'Offer accepted',
             Candidate::STAGE_HIRED => 'Hired',
             Candidate::STAGE_REJECTED => 'Rejected',
         ];

         $stageText = $stageLabels[$candidate->stage] ?? ucfirst(str_replace('_', ' ', $candidate->stage ?? '1st interview'));
         
         $designationTitle = '';
         if (is_string($candidate->designation)) {
             $designationTitle = $candidate->designation;
         } elseif (is_object($candidate->designation)) {
             $designationTitle = $candidate->designation->title ?? $candidate->designation->name ?? '';
         }

         $departmentName = '';
         if (is_string($candidate->department)) {
             $departmentName = $candidate->department;
         } elseif (is_object($candidate->department)) {
             $departmentName = $candidate->department->name ?? '';
         }
         
         $subtitleMeta = array_filter([$designationTitle, $departmentName, $stageText]);
         $subtitleStr = implode(' — ', array_slice($subtitleMeta, 0, 2));

         return response()->json([
             'success' => true,
             'candidate' => [
                 'id' => $candidate->id,
                 'name' => $candidate->name,
                 'designation' => $designationTitle,
                 'department' => $departmentName,
                 'stage' => $candidate->stage,
                 'stage_label' => $stageText,
                 'subtitle_str' => $subtitleStr,
                 'aggregate_rating' => $candidate->rating
             ],
             'current_user' => [
                 'id' => auth()->id(),
                 'name' => auth()->user()?->name ?? 'User',
                 'role' => auth()->user()?->role,
                 'is_super_admin' => (bool)(auth()->user()?->is_super_admin || auth()->user()?->role === \App\Models\User::ROLE_SUPER_ADMIN)
             ],
             'my_rating' => $myRating,
             'ratings_so_far' => $ratingsSoFar
         ]);
     }

     public function storeCandidateRating(Request $request, Candidate $candidate)
     {
         $request->validate([
             'overall_score' => 'required|numeric|min:1|max:5',
             'recommendation' => 'required|string|in:strong_no,no,yes,strong_yes',
             'area_ratings' => 'nullable|array',
             'notes' => 'nullable|string|max:5000',
             'rating_id' => 'nullable|integer|exists:candidate_ratings,id',
         ]);

         $user = auth()->user();
         $targetUserId = $user->id;

         if ($request->filled('rating_id')) {
             $existingRating = CandidateRating::where('id', $request->rating_id)
                 ->where('candidate_id', $candidate->id)
                 ->first();

             if ($existingRating) {
                 if ($existingRating->user_id !== $user->id && !in_array($user->role, [User::ROLE_SUPER_ADMIN, User::ROLE_HR_ADMIN]) && !$user->is_super_admin) {
                     return response()->json([
                         'success' => false,
                         'message' => 'Unauthorized to edit this user rating.'
                     ], 403);
                 }
                 $targetUserId = $existingRating->user_id;
             }
         }

         $rating = CandidateRating::updateOrCreate(
             [
                 'candidate_id' => $candidate->id,
                 'user_id' => $targetUserId,
             ],
             [
                 'overall_score' => $request->overall_score,
                 'recommendation' => $request->recommendation,
                 'area_ratings' => $request->area_ratings ?? [],
                 'notes' => $request->notes,
             ]
         );

         $aggregateRating = $candidate->updateAggregateRating();
         $ratingsCount = $candidate->ratings()->count();

         return response()->json([
             'success' => true,
             'message' => 'Rating saved successfully.',
             'rating' => $rating,
             'aggregate_rating' => $aggregateRating,
             'ratings_count' => $ratingsCount
         ]);
     }

     public function deleteCandidateRating(CandidateRating $rating)
     {
         $user = auth()->user();

         if ($rating->user_id !== $user->id && !in_array($user->role, [User::ROLE_SUPER_ADMIN, User::ROLE_HR_ADMIN]) && !$user->is_super_admin) {
             return response()->json([
                 'success' => false,
                 'message' => 'Unauthorized to delete this rating.'
             ], 403);
         }

         $candidate = $rating->candidate;
         $rating->delete();

         $aggregateRating = $candidate ? $candidate->updateAggregateRating() : null;
         $ratingsCount = $candidate ? $candidate->ratings()->count() : 0;

         return response()->json([
             'success' => true,
             'message' => 'Rating deleted successfully.',
             'aggregate_rating' => $aggregateRating,
             'ratings_count' => $ratingsCount
         ]);
     }

     public function cvIndexStatus()
     {
         $totalActive = Candidate::where('is_archived', 0)->count();
         $indexedActive = Candidate::where('is_archived', 0)->whereNotNull('parsed_content')->where('parsed_content', '!=', '')->count();
         $totalAll = Candidate::count();
         $indexedAll = Candidate::whereNotNull('parsed_content')->where('parsed_content', '!=', '')->count();
         $percentage = $totalActive > 0 ? round(($indexedActive / $totalActive) * 100) : 100;

         return response()->json([
             'total_active' => $totalActive,
             'indexed_active' => $indexedActive,
             'unindexed_active' => max(0, $totalActive - $indexedActive),
             'percentage_active' => $percentage,
             'total_all' => $totalAll,
             'indexed_all' => $indexedAll,
         ]);
     }

     public function triggerCvIndexing(\Illuminate\Http\Request $request)
     {
         $user = auth()->user();
         if (!$user->isAdmin() && !$user->isHR()) {
             return response()->json(['error' => 'Unauthorized'], 403);
         }

         // Check if exec() is allowed on this server
         $disabledFunctions = explode(',', (string) ini_get('disable_functions'));
         $disabledFunctions = array_map('trim', $disabledFunctions);
         $canExec = function_exists('exec') && !in_array('exec', $disabledFunctions);

         if ($canExec) {
             try {
                 $artisanPath = base_path('artisan');
                 $cmd = 'php ' . escapeshellarg($artisanPath) . ' candidates:index-cvs --active-only > /dev/null 2>&1 &';
                 @\exec($cmd);

                 return response()->json([
                     'success' => true,
                     'mode' => 'background',
                     'message' => 'Background indexing process started successfully.'
                 ]);
             } catch (\Throwable $e) {
                 // Fallback to in-process execution below
             }
         }

         // Fallback for servers where exec() is disabled in php.ini (e.g. cPanel / shared hosting):
         // Process candidates directly in-process in safe batches of 15
         $batchSize = 15;
         try {
             \Illuminate\Support\Facades\Artisan::call('candidates:index-cvs', [
                 '--limit' => $batchSize,
                 '--active-only' => true
             ]);
         } catch (\Throwable $e) {
             \Illuminate\Support\Facades\Log::error('In-process CV indexing error: ' . $e->getMessage());
         }

         $totalActive = \App\Models\Candidate::where('is_archived', 0)
             ->whereNotNull('cv_path')
             ->where('cv_path', '!=', '')
             ->count();

         $unindexedActive = \App\Models\Candidate::where('is_archived', 0)
             ->whereNotNull('cv_path')
             ->where('cv_path', '!=', '')
             ->where(function ($q) {
                 $q->whereNull('parsed_content')->orWhere('parsed_content', '');
             })
             ->count();

         $indexedActive = $totalActive - $unindexedActive;
         $pct = $totalActive > 0 ? round(($indexedActive / $totalActive) * 100) : 100;

         return response()->json([
             'success' => true,
             'mode' => 'batch',
             'total_active' => $totalActive,
             'indexed_active' => $indexedActive,
             'unindexed_active' => $unindexedActive,
             'percentage_active' => $pct,
             'has_more' => ($unindexedActive > 0),
             'message' => ($unindexedActive > 0) ? "Indexed {$batchSize} CVs. Continuing..." : "All active CVs indexed!"
         ]);
     }
}

